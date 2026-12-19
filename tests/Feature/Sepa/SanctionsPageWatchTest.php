<?php

declare(strict_types=1);

use App\Domain\Sepa\Models\SepaException;
use App\Notifications\SepaOnCallPage;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
 * Step 5c of the sanctions work (legal review of 2026-12-18, point M5): the
 * terrorism list of the Financial Crime Investigation Service exists only as
 * a table on a web page, so its people are entered by hand. A check reads the
 * table every hour and tells the person on call when it changes.
 */

const WATCH_URL = 'https://fntt.example.test/lt/tarptautines-finansines-sankcijos/JT-STR-1373-sarasas/';

beforeEach(function (): void {
    config([
        'cache.default'                                   => 'array',
        'sepa.enabled'                                    => true,
        'sepa.screening.provider'                         => 'eu',
        'sepa.screening.watched_pages.fntt_terrorism.url' => WATCH_URL,
        'sepa.on_call.email'                              => 'oncall@example.test',
    ]);
    Notification::fake();
});

function watchPage(string $rows): string
{
    return '<html><head><title>Sąrašas</title><script>var t = ' . random_int(1, 999999) . ';</script></head><body><p>Atnaujinta ' . random_int(1, 999999) . '</p>'
        . '<table><tr><th>Data</th><th>Įsakymo nr.</th><th>Vardas</th></tr>' . $rows . '</table></body></html>';
}

/** @return list<string> */
function watchPages(): array
{
    $texts = [];
    try {
        Notification::assertSentOnDemand(SepaOnCallPage::class, function (SepaOnCallPage $page) use (&$texts): bool {
            $texts[] = $page->text;

            return true;
        });
    } catch (PHPUnit\Framework\AssertionFailedError) {
        return [];
    }

    return $texts;
}

it('stores the table at the first check and opens a task with a page when it changes', function (): void {
    Http::fake(['fntt.example.test/*' => Http::sequence()
        ->push(watchPage('<tr><td>2026-11-06</td><td>V-900</td><td>JONAS PAVYZDYS</td></tr>'))
        ->push(watchPage('<tr><td>2026-11-06</td><td>V-900</td><td>JONAS PAVYZDYS</td></tr>'))
        ->push(watchPage('<tr><td>2026-11-06</td><td>V-900</td><td>JONAS PAVYZDYS</td></tr><tr><td>2026-12-19</td><td>V-901</td><td>PETRAS PAVYZDYS</td></tr>'))
        ->push(watchPage('<tr><td>2026-11-06</td><td>V-900</td><td>JONAS PAVYZDYS</td></tr><tr><td>2026-12-19</td><td>V-901</td><td>PETRAS PAVYZDYS</td></tr>'))]);

    $this->artisan('sepa:sanctions-watch')->expectsOutputToContain('The page of the terrorism list of the Financial Crime Investigation Service was read for the first time.')->assertSuccessful();
    $this->artisan('sepa:sanctions-watch')->expectsOutputToContain('The page of the terrorism list of the Financial Crime Investigation Service has not changed.')->assertSuccessful();
    expect(SepaException::query()->count())->toBe(0)->and(watchPages())->toBe([]);

    $this->artisan('sepa:sanctions-watch')->assertSuccessful();
    $this->artisan('sepa:sanctions-watch')->assertSuccessful();

    $task = SepaException::query()->sole();
    $pages = watchPages();
    expect($task->type)->toBe('sanctions_list_page_changed')
        ->and($task->details['page'] ?? null)->toBe('fntt_terrorism')
        ->and((string) ($task->details['text'] ?? ''))->toContain('PETRAS PAVYZDYS')
        ->and($pages)->toHaveCount(1)
        ->and($pages[0])->toContain('The page of the terrorism list of the Financial Crime Investigation Service changed.')
        ->and($pages[0])->toContain('enter or retire the entries by hand');
});

it('pages once for each version of a page that switches between two versions', function (): void {
    $one = watchPage('<tr><td>V-900</td></tr>');
    $two = watchPage('<tr><td>V-900</td></tr><tr><td>V-901</td></tr>');
    Http::fake(['fntt.example.test/*' => Http::sequence()->push($one)->push($two)->push($one)->push($two)->push($one)]);

    foreach (range(1, 5) as $run) {
        $this->artisan('sepa:sanctions-watch')->assertSuccessful();
    }

    expect(watchPages())->toHaveCount(2)
        ->and(SepaException::query()->count())->toBe(2);
});

it('pages again when the page returns to a version whose task was already resolved', function (): void {
    $one = watchPage('<tr><td>V-900</td></tr>');
    $two = watchPage('<tr><td>V-900</td></tr><tr><td>V-901</td></tr>');
    Http::fake(['fntt.example.test/*' => Http::sequence()->push($one)->push($two)->push($one)->push($two)]);

    foreach (range(1, 4) as $run) {
        $this->artisan('sepa:sanctions-watch')->assertSuccessful();
        SepaException::query()->update(['status' => SepaException::RESOLVED]);
    }

    expect(watchPages())->toHaveCount(3)
        ->and(SepaException::query()->count())->toBe(3);
});

it('pages once when the page cannot be read, and again after it worked in between', function (): void {
    Http::fake(['fntt.example.test/*' => Http::sequence()
        ->push(watchPage('<tr><td>V-900</td></tr>'))
        ->push('', 503)
        ->push('<html><body>No table here.</body></html>')
        ->push(watchPage('<tr><td>V-900</td></tr>'))
        ->push('', 503)]);

    foreach (range(1, 5) as $run) {
        $this->artisan('sepa:sanctions-watch');
    }

    $pages = watchPages();
    expect($pages)->toHaveCount(2)
        ->and($pages[0])->toContain('The page of the terrorism list of the Financial Crime Investigation Service could not be read.')
        ->and($pages[0])->toContain('The entries entered by hand stay in force.')
        ->and(SepaException::query()->count())->toBe(0);
});

it('does nothing while SEPA screening against the lists is off', function (): void {
    config(['sepa.screening.provider' => 'simulated']);
    Http::fake();

    $this->artisan('sepa:sanctions-watch')->assertSuccessful();

    Http::assertNothingSent();
});

it('runs every hour', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'sepa:sanctions-watch'));

    expect($event)->toBeInstanceOf(Event::class);
    assert($event instanceof Event);
    expect($event->expression)->toBe('30 * * * *');
});
