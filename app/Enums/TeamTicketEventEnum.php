<?php

namespace App\Enums;

use App\Settings\GeneralSettings;
use Illuminate\Support\Facades\Lang;
use App\Models\Ticket;

/**
 * Events of the team-ticket notification matrix (agreement §8).
 */
enum TeamTicketEventEnum: string
{
    case Opened = 'opened';
    case Assigned = 'assigned';
    case Started = 'started';
    case Held = 'held';
    case HoldOverdue = 'hold_overdue';
    case Resolved = 'resolved';
    case ResolutionRejected = 'resolution_rejected';
    case Closed = 'closed';
    case Reopened = 'reopened';
    case Transferred = 'transferred';
    case ReturnedToPool = 'returned_to_pool';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case ResponseWarning = 'response_warning';
    case ResponseBreached = 'response_breached';
    case SlaWarning = 'sla_warning';
    case SlaBreached = 'sla_breached';
    case SlaEscalated = 'sla_escalated';
    case ExemptionRequested = 'exemption_requested';
    case ExemptionDecided = 'exemption_decided';
    case WatcherAdded = 'watcher_added';
    case RequesterReplied = 'requester_replied';
    case ApprovalRequested = 'approval_requested';
    case ApprovalReminder = 'approval_reminder';
    case ApprovalApproved = 'approval_approved';
    case ApprovalDeclined = 'approval_declined';
    case ApprovalOverridden = 'approval_overridden';

    public const AUDIENCE_REQUESTER = 'requester';

    public const AUDIENCE_WATCHER = 'watcher';

    public const AUDIENCE_APPROVER = 'approver';

    /**
     * The words follow who reads them: the requester and the CC people get
     * their own text where the team's ("Ekibinize yeni talep, atayın")
     * would be wrong for them.
     */
    public function title(?string $audience = null): string
    {
        return __($this->key('', $audience));
    }

    public function description(?string $audience = null): string
    {
        return __($this->key('_desc', $audience), ['percent' => app(GeneralSettings::class)->sla_warning_percent]);
    }

    private function key(string $suffix, ?string $audience): string
    {
        $own = 'ui.event_'.$this->value.'_'.$audience.$suffix;

        return $audience !== null && Lang::has($own) ? $own : 'ui.event_'.$this->value.$suffix;
    }

    public function color(): string
    {
        return match ($this) {
            self::Resolved, self::Closed => '#198754',
            self::SlaWarning, self::ResponseWarning, self::Held, self::HoldOverdue => '#d97706',
            self::SlaBreached, self::ResponseBreached, self::SlaEscalated, self::ResolutionRejected, self::Cancelled, self::Rejected => '#dc3545',
            self::ExemptionRequested, self::ExemptionDecided => '#6f42c1',
            default => '#0d6efd',
        };
    }

    public function filamentColor(): string
    {
        return match ($this) {
            self::Resolved, self::Closed => 'success',
            self::SlaWarning, self::ResponseWarning, self::Held, self::HoldOverdue => 'warning',
            self::SlaBreached, self::ResponseBreached, self::SlaEscalated, self::ResolutionRejected, self::Cancelled, self::Rejected => 'danger',
            default => 'info',
        };
    }

    /**
     * The part of the request page a notice is about: tapping it opens the
     * page there. Openings and assignments start at the top (the summary).
     */
    public function section(): ?string
    {
        return match ($this) {
            self::ApprovalRequested, self::ApprovalReminder, self::ApprovalApproved,
            self::ApprovalDeclined, self::ApprovalOverridden => Ticket::SECTION_APPROVAL,
            self::ResponseWarning, self::ResponseBreached, self::SlaWarning, self::SlaBreached,
            self::SlaEscalated, self::ExemptionRequested, self::ExemptionDecided => Ticket::SECTION_SLA,
            self::Opened, self::Assigned => null,
            default => Ticket::SECTION_ACTIVITY,
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Opened => 'heroicon-o-inbox-arrow-down',
            self::Assigned => 'heroicon-o-user-plus',
            self::Started => 'heroicon-o-play',
            self::Held => 'heroicon-o-pause',
            self::HoldOverdue => 'heroicon-o-clock',
            self::Resolved => 'heroicon-o-check-badge',
            self::ResolutionRejected => 'heroicon-o-hand-thumb-down',
            self::Closed => 'heroicon-o-lock-closed',
            self::Reopened => 'heroicon-o-arrow-uturn-left',
            self::Transferred => 'heroicon-o-arrows-right-left',
            self::ReturnedToPool => 'heroicon-o-arrow-uturn-down',
            self::Rejected => 'heroicon-o-no-symbol',
            self::Cancelled => 'heroicon-o-x-circle',
            self::SlaWarning, self::ResponseWarning => 'heroicon-o-exclamation-triangle',
            self::SlaBreached, self::ResponseBreached, self::SlaEscalated => 'heroicon-o-fire',
            self::ExemptionRequested, self::ExemptionDecided => 'heroicon-o-scale',
            self::WatcherAdded => 'heroicon-o-eye',
            self::RequesterReplied => 'heroicon-o-chat-bubble-left-ellipsis',
            self::ApprovalRequested, self::ApprovalReminder, self::ApprovalApproved => 'heroicon-o-shield-check',
            self::ApprovalDeclined, self::ApprovalOverridden => 'heroicon-o-shield-exclamation',
        };
    }
}
