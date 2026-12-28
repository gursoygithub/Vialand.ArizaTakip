<?php

namespace Tests\Feature;

use App\Enums\ActiveStatusEnum;
use App\Enums\TaskPriorityEnum;
use App\Enums\UserStatusEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Filament\Resources\TeamTicketResource\Pages\ListTeamTickets;
use App\Filament\Resources\TeamTicketResource\Pages\ViewTeamTicket;
use App\Livewire\RequestNews;
use App\Models\Employee;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketMute;
use App\Models\TicketView;
use App\Models\User;
use App\Notifications\TicketCommentNotification;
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

    public function test_an_open_page_asks_for_a_redraw_when_something_changed(): void
    {
        $this->actingAs($this->member);
        Livewire::test(ViewTeamTicket::class, ['record' => $this->ticket->id])->assertOk();
        $news = Livewire::test(RequestNews::class, ['ticketId' => $this->ticket->id]);

        $news->call('$refresh')->assertNotDispatched('request-changed');

        app(TicketCommentService::class)->addComment($this->ticket->fresh(), $this->requester, 'Bir not.');
        $news->call('$refresh')->assertDispatched('request-changed');
        $news->call('$refresh')->assertNotDispatched('request-changed');

        // Remaining time moves on without anybody doing anything.
        $this->travel(1)->minute();
        $news->call('$refresh')->assertDispatched('request-changed');
    }

    public function test_a_note_read_on_the_open_page_is_no_longer_new(): void
    {
        $this->actingAs($this->member);
        $page = Livewire::test(ViewTeamTicket::class, ['record' => $this->ticket->id]);
        $news = Livewire::test(RequestNews::class, ['ticketId' => $this->ticket->id]);
        $this->travel(1)->minute();
        $this->note($this->requester, 'Yeni bilgi.');
        $id = (int) $this->ticket->statusHistories()->max('id');

        $page->assertDontSee('Yeni bilgi.')->call('refreshRequest')->assertSee('Yeni bilgi.')->assertSeeHtml('id="not-'.$id.'"');
        $new = fn (): int => (int) app(TicketViews::class)->withNoteCounts(Ticket::query()->whereKey($this->ticket->id), $this->member)->first()->new_notes_count;
        $this->assertSame(1, $new());

        $news->call('$refresh')->assertSeeHtml('data-request-news="'.$id.'"')
            ->call('seen', $id)->assertDontSee(__('ui.news_show'));
        $this->assertSame(0, $new());
        $this->assertSame(1, TicketView::query()->where('user_id', $this->member->id)->value('view_count'));
    }

    public function test_a_notice_opens_the_page_at_its_note(): void
    {
        $note = app(TicketCommentService::class)->addComment($this->ticket->fresh(), $this->member, 'Bakıyorum.');

        Notification::assertSentTo($this->requester, TicketCommentNotification::class,
            fn (TicketCommentNotification $notice): bool => $notice->toDatabase($this->requester)['actions'][0]['url'] === url('/requests/'.$this->ticket->id).'#not-'.$note->id);
    }

    public function test_a_person_has_the_same_name_in_the_history_and_in_notices(): void
    {
        // HR knows them by the Keycloak account; the e-mails differ.
        $this->requester->employee->forceFill(['keycloak_sub' => 'kc-1', 'email' => 'ik@example.com', 'name' => 'İK ADI SOYADI'])->save();
        $this->requester->forceFill(['keycloak_sub' => 'kc-1', 'name' => 'Hesap Adı'])->save();
        $this->requester = $this->requester->fresh();
        $this->note($this->requester, 'Merhaba.');

        $this->actingAs($this->member);
        Livewire::test(ViewTeamTicket::class, ['record' => $this->ticket->id])->assertSee('İK ADI SOYADI')->assertDontSee('Hesap Adı');
    }

    public function test_whoever_loses_sight_of_a_request_leaves_its_open_page(): void
    {
        $this->actingAs($this->member);
        $page = Livewire::test(ViewTeamTicket::class, ['record' => $this->ticket->id])->assertOk();
        $news = Livewire::test(RequestNews::class, ['ticketId' => $this->ticket->id]);

        $this->ticket->team->members()->detach($this->member->employee->id);
        $this->note($this->requester, 'Artık görmemeli.');

        $news->call('$refresh')->assertDispatched('request-changed')->assertDontSee(__('ui.news_show'));
        $page->call('refreshRequest')->assertRedirect(TeamTicketResource::getUrl('index'))->assertDontSee('Artık görmemeli.');

        $news->call('seen', 999);
        $this->assertSame(0, TicketView::query()->where('user_id', $this->member->id)->where('last_viewed_at', '>=', now())->count());
    }
}
