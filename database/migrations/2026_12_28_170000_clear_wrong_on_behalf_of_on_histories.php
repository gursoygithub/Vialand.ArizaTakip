<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Every row of somebody holding any delegation on the team used to be
     * marked "… adına". Clears it where the step cannot have used a
     * delegated right: notes, opening, own work on the request, taking it
     * from the pool or giving one's own back.
     */
    public function up(): void
    {
        $people = [];

        foreach (DB::table('ticket_status_histories')->whereNotNull('on_behalf_of_employee_id')->orderBy('id')->get() as $row) {
            $ids = $people[$row->changed_by] ??= User::withoutGlobalScopes()->find($row->changed_by)?->employeeIds() ?? [];

            if ($this->isOwnStep($row, $ids)) {
                DB::table('ticket_status_histories')->where('id', $row->id)->update(['on_behalf_of_employee_id' => null]);
            }
        }
    }

    /**
     * Statuses: 10 open, 11 assigned, 12 in progress, 13 resolved, 14
     * closed, 15 on hold, 16 cancelled, 18 waiting for approval.
     *
     * @param  array<int, int>  $employeeIds
     */
    private function isOwnStep(object $row, array $employeeIds): bool
    {
        [$from, $to] = [$row->from_status === null ? null : (int) $row->from_status, (int) $row->to_status];
        $at = Carbon::parse($row->created_at);
        $moment = [$at->copy()->subSeconds(5), $at->copy()->addSeconds(5)];
        $assignments = fn () => DB::table('ticket_assignments')->where('ticket_id', $row->ticket_id)->whereIn('employee_id', $employeeIds);

        return match (true) {
            $row->kind === 'approval', $from === 18 => ! DB::table('ticket_approvals')->where('ticket_id', $row->ticket_id)
                ->where('decided_by', $row->changed_by)->whereNotNull('on_behalf_of_employee_id')->exists(),
            $row->kind === 'transfer' => false,
            $row->kind === 'pool' => $assignments()->where('end_reason', 'released')->whereBetween('ended_at', $moment)->exists(),
            $row->kind !== null, $from === null, $from === $to => true,
            $to === 11 => in_array($from, [13, 14], true) || $assignments()->where('self_assigned', true)->whereBetween('started_at', $moment)->exists(),
            $from === 15 && $to === 12 => $assignments()->where('started_at', '<=', $at)
                ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>=', $at))->exists(),
            default => in_array([$from, $to], [[11, 12], [12, 15], [12, 13], [13, 12], [13, 14], [14, 10]], true),
        };
    }

    public function down(): void {}
};
