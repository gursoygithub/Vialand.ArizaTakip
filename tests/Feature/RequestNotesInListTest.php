<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Livewire\RequestNews;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketMute;
use App\Models\TicketView;
use App\Models\User;
use App\Services\FcmService;
use App\Services\TicketCommentService;
use App\Services\TicketViews;
use App\Services\TicketWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The "Notlar" column of the request list: how many notes there are and
 * which of them this person has not seen.
 */
class RequestNotesInListTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;

    private User $member;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-21 09:00:00'));
        Notification::fake();
        $this->mock(FcmService::class, fn (MockInterface $mock) => $mock->shouldReceive('sendToUser', 'sendToUsers')->andReturnNull());

        foreach (['view_any_team::ticket', 'view_team::ticket'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->requester = $this->person('Talep Sahibi');
        $this->member = $this->person('Ali Yılmaz');
        $team = Team::factory()->create(['supervisor_employee_id' => $this->person('Amir')->employee->id]);
        $team->members()->attach($this->member->employee->id);
        $this->ticket = app(TicketWorkflowService::class)->open($this->requester, $team, TaskPriorityEnum::Medium, 'Çalışmıyor.', [], ['title' => 'Yazıcı']);
        $this->travel(1)->minute();
    }

    private function person(string $name): User
    {
        $email = fake()->unique()->safeEmail();
        Employee::factory()->create(['name' => $name, 'email' => $email, 'status' => ActiveStatusEnum::ACTIVE]);
        $user = User::factory()->create(['name' => $name, 'email' => $email, 'username' => 'u'.fake()->unique()->numerify('#######'), 'status' => UserStatusEnum::ACTIVE]);

        return $user->givePermissionTo('view_any_team::ticket', 'view_team::ticket');
    }

    private function note(User $by, string $text = 'Ne zaman gelirsiniz?'): void
    {
        app(TicketCommentService::class)->addComment($this->ticket->fresh(), $by, $text);
        $this->travel(1)->minute();
    }

    /**
     * @return array{0: int, 1: int} all notes, new notes
     */
    private function counts(User $user): array
    {
        $views = app(TicketViews::class);
        $row = $views->withNoteCounts(Ticket::query(), $user)->findOrFail($this->ticket->id);
        $this->assertSame($row->new_notes_count > 0, $views->withNewNotes(Ticket::query(), $user)->exists(), 'the filter agrees with the badge');

        return [(int) $row->notes_count, (int) $row->new_notes_count];
    }

    public function test_a_note_is_new_until_the_request_is_opened(): void
    {
        $this->assertSame([0, 0], $this->counts($this->member), 'steps are no notes');

        $this->note($this->requester);
        $this->assertSame([1, 1], $this->counts($this->member));
        $this->assertSame([1, 0], $this->counts($this->requester), 'one\'s own note is not new');

        $this->actingAs($this->member);
        Livewire::test(ViewTeamTicket::class, ['record' => $this->ticket->id])->assertOk();
        $this->travel(1)->minute();
        $this->assertSame([1, 0], $this->counts($this->member));

        $this->note($this->requester, 'Hâlâ bekliyorum.');
        $this->assertSame([2, 1], $this->counts($this->member));
    }

    public function test_answering_without_reopening_the_page_counts_as_seen(): void
    {
        $this->note($this->requester);
        $this->note($this->member, 'Yarın.');

        $this->assertSame([2, 0], $this->counts($this->member));
        $this->assertSame([2, 1], $this->counts($this->requester));
    }

    public function test_muted_requests_and_forgotten_visits_do_not_light_up(): void
    {
        $this->note($this->requester);
        $mute = TicketMute::query()->create(['ticket_id' => $this->ticket->id, 'user_id' => $this->member->id]);
        $this->assertSame([1, 0], $this->counts($this->member));
        $mute->delete();

        app(TicketViews::class)->record($this->ticket, $this->member);
        $this->travel(120)->days();
        $this->artisan('system:prune');
        $this->assertSame(0, TicketView::query()->count());
        $this->assertSame([1, 0], $this->counts($this->member));
    }

    public function test_the_list_shows_the_badge_and_links_to_the_notes(): void
    {
        $this->note($this->requester, 'Toner <b>bitti</b>');
        $this->actingAs($this->member);

        Livewire::test(ListTeamTickets::class, ['activeTab' => 'team'])
            ->assertCanSeeTableRecords([$this->ticket])
            ->assertSee(__('ui.list_notes_new', ['count' => 1]))
            ->assertSee('Talep Sahibi, ')
            ->assertSeeHtml('#'.Ticket::SECTION_ACTIVITY)
            ->filterTable('new_notes')
            ->assertCanSeeTableRecords([$this->ticket]);

        app(TicketViews::class)->record($this->ticket, $this->member);

        Livewire::test(ListTeamTickets::class, ['activeTab' => 'team'])
            ->assertDontSee(__('ui.list_notes_new', ['count' => 1]))
            ->filterTable('new_notes')
            ->assertCanNotSeeTableRecords([$this->ticket]);
    }

    public function test_the_first_click_on_the_column_brings_the_latest_note_up(): void
    {
        $open = fn (string $title): Ticket => app(TicketWorkflowService::class)->open($this->requester, $this->ticket->team, TaskPriorityEnum::Medium, 'x', [], ['title' => $title]);
        $silent = $this->ticket;
        $older = $open('Eski not');
        $latest = $open('Son not');
        $this->ticket = $latest;
        $this->note($this->requester);
        $this->ticket = $older;
        $this->note($this->requester);
        $this->ticket = $latest;
        $this->note($this->requester);
        $this->travel(1)->minute();
        $newest = $open('Yeni, notsuz');
        $this->actingAs($this->member);

        Livewire::test(ListTeamTickets::class, ['activeTab' => 'team'])
            ->assertCanSeeTableRecords([$newest, $latest, $older, $silent])
            ->sortTable('notes_count')
            ->assertCanSeeTableRecords([$latest, $older, $newest, $silent], inOrder: true)
            ->sortTable('notes_count', 'desc')
            ->assertCanSeeTableRecords([$older, $latest, $newest, $silent], inOrder: true);
    }

    public function test_an_open_page_tells_about_what_others_add(): void
    {
        $this->note($this->requester);
        $this->actingAs($this->member);
        Livewire::test(ViewTeamTicket::class, ['record' => $this->ticket->id])->assertOk()->assertSeeLivewire(RequestNews::class);

        $news = Livewire::test(RequestNews::class, ['ticketId' => $this->ticket->id])->assertDontSee(__('ui.news_show'));

        $this->note($this->requester, 'Bir şey daha.');
        $news->call('$refresh')->assertSee(__('ui.news_notes', ['count' => 1, 'by' => 'Talep Sahibi']))->assertSee(__('ui.news_show'));

        // Own note: the page has been drawn again with everything on it.
        $this->note($this->member, 'Tamam.');
        $news->call('$refresh')->assertDontSee(__('ui.news_show'));

        app(TicketWorkflowService::class)->cancel($this->ticket->fresh(), $this->requester, 'Gerek kalmadı.');
        $news->call('$refresh')->assertSee(__('ui.news_steps'));

        // Somebody who may not see the request learns nothing.
        $this->actingAs($this->person('Yabancı'));
        $news->call('$refresh')->assertDontSee(__('ui.news_show'));
    }
}
