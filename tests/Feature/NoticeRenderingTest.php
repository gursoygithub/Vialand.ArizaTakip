<?php

namespace Tests\Feature;

use App\Enums\TeamTicketEventEnum;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\TeamTicketNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every team-ticket notice, for every reader, renders as bell and mail:
 * notification fakes in other tests never build them.
 */
class NoticeRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_notice_renders_for_every_reader(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $ticket = Ticket::factory()->create(['title' => 'Deneme konusu']);
        $user = User::factory()->create();
        foreach (TeamTicketEventEnum::cases() as $event) {
            foreach ([null, TeamTicketEventEnum::AUDIENCE_REQUESTER, TeamTicketEventEnum::AUDIENCE_WATCHER, TeamTicketEventEnum::AUDIENCE_APPROVER] as $aud) {
                $n = new TeamTicketNotification($ticket, $event, ['database', 'mail'], 'Ali', 'not', $aud);
                $n->toDatabase($user);
                $n->toMail($user)->render();
            }
        }
        $this->assertTrue(true);
    }
}
