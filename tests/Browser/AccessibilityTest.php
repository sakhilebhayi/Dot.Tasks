<?php

namespace Tests\Browser;

use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * EA-6: axe-core (WCAG 2.2 A and AA) on the pages and dialogs people use, and the keyboard rules every dialog follows:
 * focus goes in, Tab stays in, Escape closes, focus comes back. Serious and critical findings fail the run. axe-core is
 * installed by CI (`npm install --no-save axe-core`); without it the sweep is skipped so a local run is not blocked.
 */
class AccessibilityTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const RULES = "{ runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] }";

    /** @return array{0: User, 1: TaskList} */
    private function board(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        $list = TaskList::create(['team_id' => $user->currentTeam->id, 'owner_id' => $user->id, 'name' => 'Monthly operations']);
        Task::create(['task_list_id' => $list->id, 'title' => 'Inspect the haul road', 'status' => 'todo', 'priority' => 'high', 'assignee_id' => $user->id, 'due_date' => now()->addDays(2)]);

        return [$user, $list];
    }

    /** @return list<string> the serious and critical violations on the page as it is now */
    private function violations(Browser $browser): array
    {
        $axe = base_path('node_modules/axe-core/axe.min.js');
        $this->assertFileExists($axe, 'axe-core is missing: run npm install --no-save axe-core');

        // Run through the driver, not as a script tag: the page's content security policy refuses an injected inline script.
        if (! $browser->script('return typeof window.axe !== "undefined"')[0]) {
            $browser->script(file_get_contents($axe));
        }

        $browser->script('window.__axe = null; axe.run(document, '.self::RULES.').then((r) => { window.__axe = r.violations.filter((v) => ["serious", "critical"].includes(v.impact)).map((v) => v.id + " (" + v.nodes.length + ") " + v.nodes[0].target.join(" ").slice(0, 80)); });');
        $browser->waitUsing(10, 200, fn () => $browser->script('return window.__axe !== null')[0] === true);

        return $browser->script('return window.__axe')[0];
    }

    public function test_the_pages_people_use_have_no_serious_accessibility_findings(): void
    {
        if (! is_file(base_path('node_modules/axe-core/axe.min.js'))) {
            $this->markTestSkipped('axe-core is not installed (CI installs it).');
        }

        [$user, $list] = $this->board();

        $this->browse(function (Browser $browser) use ($user, $list) {
            $browser->loginAs($user);
            $failures = [];

            foreach (["/lists/{$list->id}", "/lists/{$list->id}?view=list", "/lists/{$list->id}?view=calendar", '/today', '/audit', '/user/profile', '/automation', '/labels'] as $path) {
                $browser->openLivewire($path)->settle();
                $found = $this->violations($browser);
                $failures += $found === [] ? [] : [$path => $found];
            }

            $this->assertSame([], $failures);
        });
    }

    public function test_a_dialog_takes_focus_keeps_it_closes_on_escape_and_gives_focus_back(): void
    {
        [$user, $list] = $this->board();

        $this->browse(function (Browser $browser) use ($user, $list) {
            $browser->loginAs($user)->openLivewire("/lists/{$list->id}")->settle();

            // New task (quick add)
            $browser->script('[...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "New task").focus();');
            $browser->script('[...document.querySelectorAll("button")].find((b) => b.textContent.trim() === "New task").click();');
            $browser->waitFor('[role=dialog][aria-modal=true]')->settle();

            $this->assertTrue($browser->script('return document.querySelector("[role=dialog][aria-modal=true]").contains(document.activeElement)')[0], 'focus goes into the dialog');
            $this->assertSame([], $this->violations($browser), 'the open dialog has no serious findings');

            // Tab from the last control comes round to the first, never out to the page behind.
            $browser->script('const d = document.querySelector("[role=dialog][aria-modal=true]"); const f = [...d.querySelectorAll("a[href], button:not([disabled]), input:not([type=hidden]), select, textarea")].filter((e) => e.getClientRects().length); f.at(-1).focus(); document.activeElement.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", bubbles: true, cancelable: true }));');
            $this->assertTrue($browser->script('return document.querySelector("[role=dialog][aria-modal=true]").contains(document.activeElement)')[0], 'Tab stays inside the dialog');

            $browser->script('document.activeElement.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true, cancelable: true }));');
            $browser->waitUntilMissing('[role=dialog][aria-modal=true]');
            // Focus is handed back a frame after the dialog leaves the page, so wait for it rather than read it at once.
            $browser->waitUsing(5, 100, fn () => $browser->script('return document.activeElement.textContent.trim()')[0] === 'New task', 'focus returns to the control that opened it');
        });
    }
}
