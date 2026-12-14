<?php

namespace App\Services;

use App\Enums\ExemptionReasonEnum;
use App\Enums\ExemptionStatusEnum;
use App\Exceptions\TicketWorkflowException;
use App\Models\Delegation;
use App\Models\Employee;
use App\Models\SlaExemption;
use App\Models\TicketSlaCycle;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/**
 * SLA exemptions (decision 8). Whoever carries a breach — the person, or the
 * team supervisor — may ask for it to be exempted with an agreed reason. The
 * decision belongs to someone outside the team holding
 * `sla.exemption.approve`; nobody can clear their own or their team's breach.
 * An approved exemption takes the cycle out of every performance figure.
 */
class SlaExemptionService
{
    public const PERMISSION_APPROVE = 'sla.exemption.approve';

    public function __construct(private TeamTicketNotifier $notifier) {}

    public function canRequest(TicketSlaCycle $cycle, User $user): bool
    {
        if (! $cycle->resolution_breached || $cycle->exempted || $this->hasOpenOrApproved($cycle)) {
            return false;
        }

        if ($user->hasRole('super_admin')) {
            return true;
        }

        $employeeIds = $user->employeeIds();

        return array_intersect($this->lateEmployeeIds($cycle), $employeeIds) !== []
            || ($cycle->team !== null && app(DelegationService::class)->may($user, $cycle->team, DelegationService::REQUEST_EXEMPTION));
    }

    public function request(TicketSlaCycle $cycle, User $user, ExemptionReasonEnum $reason, string $note): SlaExemption
    {
        if (trim($note) === '') {
            throw TicketWorkflowException::reasonRequired();
        }

        if (! $this->canRequest($cycle, $user)) {
            throw TicketWorkflowException::notAllowed();
        }

        $exemption = SlaExemption::create([
            'ticket_sla_cycle_id' => $cycle->id,
            'ticket_id' => $cycle->ticket_id,
            'requested_by' => $user->id,
            'reason' => $reason,
            'note' => $note,
        ]);

        $this->notifier->exemptionRequested($exemption, $this->approversFor($exemption));

        return $exemption;
    }

    /**
     * Independent of the breach: holds the permission (or decides for
     * somebody who delegated it) and is neither the requester, the person
     * charged, the team supervisor, a team member nor somebody managing the
     * team through a delegation. Deciding for a grantor needs a grantor who
     * is independent too.
     */
    public function canDecide(SlaExemption $exemption, User $user): bool
    {
        if ($exemption->status !== ExemptionStatusEnum::Pending) {
            return false;
        }

        $ownRight = $user->hasRole('super_admin') || $user->can(self::PERMISSION_APPROVE);

        if (! $this->isIndependent($exemption, $user)) {
            return false;
        }

        return $ownRight || app(DelegationService::class)->approvalGrantors($user)
            ->contains(fn (User $grantor): bool => $this->isIndependent($exemption, $grantor));
    }

    private function isIndependent(SlaExemption $exemption, User $user): bool
    {
        if ((int) $exemption->requested_by === (int) $user->id) {
            return false;
        }

        $cycle = $exemption->cycle;
        $team = $cycle->team;

        if ($team !== null && ! $user->hasRole('super_admin') && in_array((int) $team->id, app(DelegationService::class)->delegatedTeamIds($user), true)) {
            return false;
        }

        $employeeIds = $user->employeeIds();

        if ($employeeIds === []) {
            return true;
        }

        return array_intersect($this->lateEmployeeIds($cycle), $employeeIds) === []
            && ! in_array((int) $team->supervisor_employee_id, $employeeIds, true)
            && ! $team->members()->whereKey($employeeIds)->exists();
    }

    public function approve(SlaExemption $exemption, User $user, ?string $note = null): SlaExemption
    {
        return $this->decide($exemption, $user, ExemptionStatusEnum::Approved, $note);
    }

    public function reject(SlaExemption $exemption, User $user, string $note): SlaExemption
    {
        if (trim($note) === '') {
            throw TicketWorkflowException::reasonRequired();
        }

        return $this->decide($exemption, $user, ExemptionStatusEnum::Rejected, $note);
    }

    /**
     * Everybody charged with the breach, with all their HR records.
     *
     * @return array<int, int>
     */
    private function lateEmployeeIds(TicketSlaCycle $cycle): array
    {
        return app(TicketWorkflowService::class)->latePeople($cycle)
            ->flatMap(fn (Employee $employee): array => $employee->personIds())
            ->all();
    }

    /**
     * @return Collection<int, User>
     */
    public function approversFor(SlaExemption $exemption): Collection
    {
        if (! Permission::query()->where('name', self::PERMISSION_APPROVE)->exists()) {
            return collect();
        }

        $holders = User::permission(self::PERMISSION_APPROVE)->get();

        // A holder may have handed the approval over: the delegate is told
        // too, and the holder no longer when they asked for that.
        // Holders by their HR record (a delegation's grantor is a person).
        $holderByPerson = $holders->filter(fn (User $user): bool => $user->employee !== null)
            ->mapWithKeys(fn (User $user): array => [$user->employee->id => $user->id]);
        $delegations = Delegation::query()
            ->active()
            ->whereIn('grantor_employee_id', $holderByPerson->keys())
            ->whereJsonContains('rights', DelegationService::APPROVE_EXEMPTION)
            ->with('delegate')
            ->get();
        $silenced = $delegations->where('notify_mode', DelegationService::NOTIFY_DELEGATE)
            ->map(fn (Delegation $delegation): ?int => $holderByPerson[$delegation->grantor_employee_id] ?? null)
            ->filter()->all();
        $delegates = $delegations->where('notify_mode', '!=', DelegationService::NOTIFY_GRANTOR)
            ->map(fn (Delegation $delegation): ?User => $delegation->delegate?->panelUser())
            ->filter();

        return $holders->reject(fn (User $user): bool => in_array($user->id, $silenced, true))
            ->merge($delegates)
            ->unique('id')
            ->filter(fn (User $user): bool => $user->status === \App\Enums\UserStatusEnum::ACTIVE && $this->canDecide($exemption, $user))
            ->values();
    }

    private function decide(SlaExemption $exemption, User $user, ExemptionStatusEnum $status, ?string $note): SlaExemption
    {
        if (! $this->canDecide($exemption, $user)) {
            throw TicketWorkflowException::notAllowed();
        }

        $exemption = DB::transaction(function () use ($exemption, $user, $status, $note): SlaExemption {
            $exemption->update([
                'status' => $status,
                'decided_by' => $user->id,
                'decided_at' => CarbonImmutable::now(),
                'decision_note' => $note,
            ]);

            if ($status === ExemptionStatusEnum::Approved) {
                $exemption->cycle->update(['exempted' => true]);
            }

            return $exemption->fresh();
        });

        $this->notifier->exemptionDecided($exemption);

        return $exemption;
    }

    private function hasOpenOrApproved(TicketSlaCycle $cycle): bool
    {
        return $cycle->exemptions()
            ->whereIn('status', [ExemptionStatusEnum::Pending, ExemptionStatusEnum::Approved])
            ->exists();
    }
}
