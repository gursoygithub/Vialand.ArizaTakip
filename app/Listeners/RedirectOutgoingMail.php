<?php

namespace App\Listeners;

use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Test environments share real people's data, so with `mail.always_to` set
 * every mail goes to that single inbox instead. A short note at the end of
 * the mail names the intended recipients. `mail.subject_mark` ("(TEST)")
 * goes before every subject, with or without the redirect.
 */
class RedirectOutgoingMail
{
    public function handle(MessageSending $event): void
    {
        $mark = trim((string) config('mail.subject_mark'));

        if ($mark !== '' && ! str_starts_with((string) $event->message->getSubject(), $mark)) {
            $event->message->subject(trim($mark.' '.$event->message->getSubject()));
        }

        $redirectTo = config('mail.always_to');

        if (blank($redirectTo)) {
            return;
        }

        $message = $event->message;
        $intended = collect([...$message->getTo(), ...$message->getCc(), ...$message->getBcc()])
            ->map(fn (Address $address): string => $address->getAddress())
            ->unique()
            ->implode(', ');

        $message->to($redirectTo)->cc()->bcc();

        if ($intended === '') {
            return;
        }

        $note = __('ui.mail_redirect_note', ['recipients' => $intended]);

        if (is_string($html = $message->getHtmlBody())) {
            $line = '<p style="margin:24px 0 0;font-size:12px;color:#6b7280">'.e($note).'</p>';
            $message->html(str_contains($html, '</body>') ? str_replace('</body>', $line.'</body>', $html) : $html.$line);
        }

        if (is_string($text = $message->getTextBody())) {
            $message->text($text."\n\n".$note);
        }
    }
}
