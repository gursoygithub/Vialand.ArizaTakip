# Support Helpers Guide

## CompanyEmail (`App\Support\CompanyEmail`)
Classifies an address against the company domains on Sistem Ayarları
(`GeneralSettings::$mail_allowed_domains`): `corporate`, `personal`,
`invalid`, `missing`.

- `App\Listeners\BlockNonCorporateMail` cancels the mail channel of every
  notification whose address is not corporate (logged as "Mail skipped:
  address is not a company address."); the bell of the same notification
  still goes.
- CC people must have a corporate address (`TicketWorkflowService::watchersFor`);
  the CC picker only offers them. Team people may lack one (HR fixes it): the
  Ekipler screen flags them; they get the bell and the phone, no mail.
- `Employee::scopeEmailStatus()` filters by the same classes plus
  `duplicate`; used by the Personeller filter and
  `App\Exports\EmployeeEmailIssuesExport` (HR list).

## SystemAlerts (`App\Support\SystemAlerts`) and system health
What stops working is found by `App\Services\SystemHealth` (`system:check`,
every minute; a service that failed is tried again each minute) and told once, then daily, then once when it works again.
A new background job that matters: add a case to `SystemCheckEnum` with its
five `ui.system_check_*` texts and wrap the job in `SystemHealth::watch()`.
`SystemCheckEnum::allowedFailures()` says after how many failures in a row it
is told. What a site cannot tell itself (server or database down, scheduler or
mail stopped) shows on its public `/health` (`SystemHealth::canReport`), which
the other site watches (`PEER_SITE_URL`, check `peer`).
`SystemAlerts::send()` is only for single events (failed HR messages, push
keys). Page, dashboard line, bell and mail all follow `SystemAlerts::PERMISSION`.
