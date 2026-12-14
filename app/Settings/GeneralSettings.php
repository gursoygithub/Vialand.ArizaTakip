<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class GeneralSettings extends Settings
{
    /**
     * Days a ticket may wait in "Çözüldü" for the requester's confirmation
     * before it closes automatically. Copied onto the ticket when resolved.
     */
    public int $auto_close_days;

    /**
     * Days after closing during which the requester may reopen the ticket.
     * Copied onto the ticket when closed.
     */
    public int $reopen_window_days;

    /**
     * Percent of the SLA time after which a request counts as at risk: the
     * warning goes out and it turns orange.
     */
    public int $sla_warning_percent;

    /**
     * Percent of the resolution target that is left, at least, when the
     * requester answers "Çözülmedi".
     */
    public int $resolution_grace_percent;

    /**
     * Hours after an SLA breach before a still-open team ticket is escalated
     * to users with `ticket.sla.escalation`. 0 = off.
     */
    public int $sla_escalation_hours;

    /**
     * How many delegations one person may have running or waiting to start
     * at the same time (DelegationService).
     */
    public int $max_active_delegations;

    /**
     * Company e-mail domains mail may be sent to (lower case, no "@").
     *
     * @var array<int, string>
     */
    public array $mail_allowed_domains;

    public static function group(): string
    {
        return 'general';
    }
}