<?php

namespace App\Support;

/**
 * Official task templates (connected template library T6): a live layer every team sees, read from here rather than
 * copied, so an improvement reaches every team at once. A team uses one as it is, or copies it into its own templates to
 * change it. The first eight are the starters a team could always copy in; their names are kept so copying stays add-only.
 * Generic on purpose, with no figures that depend on a country's rules.
 */
final class OfficialTaskTemplates
{
    /**
     * @return array<string, array{name: string, title: string, description: string|null, priority: string, due_in_days: int|null, subtasks: list<string>, checklist: list<string>, recurrence: array{kind: string, every: int}|null, process: string|null, starter: bool}>
     */
    public static function all(): array
    {
        return [
            'employee-onboarding' => self::t('Employee onboarding', 'Onboard a new employee', null, 14, ['Prepare the contract', 'Set up equipment and access', 'Plan the first week', 'Introduce the team'], ['Contract signed', 'Banking details received', 'Safety induction done'], null, 'hiring-and-onboarding-an-employee', true),
            'monthly-reporting' => self::t('Monthly reporting', 'Prepare the monthly report', null, 5, ['Collect the figures', 'Draft the report', 'Review with the manager', 'Send it out'], ['Figures checked', 'Previous actions followed up'], null, 'building-a-monthly-performance-dashboard', true),
            'equipment-inspection' => self::t('Equipment inspection', 'Inspect equipment', null, 3, ['Inspect the equipment', 'Record what was found', 'Log any repairs needed'], ['Safety checks done', 'Inspection sheet filed'], null, 'maintaining-equipment-and-vehicles', true),
            'procurement-request' => self::t('Procurement request', 'Request a purchase', null, 7, ['Define what is needed', 'Get quotes', 'Get approval', 'Place the order'], ['Budget confirmed', 'Three quotes attached'], null, 'reordering-stock-before-it-runs-out', true),
            'incident-investigation' => self::t('Incident investigation', 'Investigate an incident', null, 3, ['Secure the scene', 'Gather statements', 'Find the cause', 'Agree corrective actions'], ['Incident reported', 'Witnesses recorded', 'Actions assigned'], null, 'reporting-an-injury-at-work', true),
            'project-handover' => self::t('Project handover', 'Hand over a project', null, 10, ['List what is complete', 'List what is open', 'Walk through it with the new owner'], ['Documents shared', 'Access transferred'], null, 'running-a-project-from-start-to-finish', true),
            'maintenance-preparation' => self::t('Maintenance preparation', 'Prepare for maintenance', null, 7, ['Plan the work', 'Order the parts', 'Schedule the shutdown', 'Brief the team'], ['Permits in place', 'Parts on site'], null, 'maintaining-equipment-and-vehicles', true),
            'customer-follow-up' => self::t('Customer follow-up', 'Follow up with a customer', null, 2, ['Review the last contact', 'Call the customer', 'Record the outcome'], ['Next step agreed'], null, 'invoicing-and-following-up', true),

            'weekly-staff-meeting' => self::t('Weekly staff meeting', 'Run the weekly staff meeting', 'Same day each week. Finishing it makes next week\'s.', 0, ['Send the agenda', 'Run the meeting', 'Share the actions'], ['Last week\'s actions reviewed', 'Each action has an owner and a date'], ['kind' => 'weekly', 'every' => 1], 'running-the-weekly-staff-meeting', false),
            'weekly-sales-pipeline' => self::t('Weekly sales pipeline review', 'Review the sales pipeline', 'Every week: what moved, what is stuck, what to chase.', 0, ['Update each open deal', 'Mark deals that are stuck', 'Agree who chases what'], ['Every deal has a next step', 'Dead deals closed'], ['kind' => 'weekly', 'every' => 1], 'reviewing-the-sales-pipeline-each-week', false),
            'monthly-bookkeeping-close' => self::t('Monthly bookkeeping close', 'Close the month\'s books', 'At the start of each month, for the month just ended.', 5, ['Reconcile every bank account', 'Capture missing slips and invoices', 'Check who owes money and whom you owe', 'Lock the month'], ['Bank balances agree', 'Petty cash counted', 'Questions sent to the bookkeeper'], ['kind' => 'monthly', 'every' => 1], 'monthly-bookkeeping-close', false),
            'monthly-management-accounts' => self::t('Monthly management accounts review', 'Review the management accounts', 'Once the books are closed: compare the month with the budget and decide what to change.', 7, ['Read the income statement against the budget', 'Look at cash and what is owed', 'Write down three decisions'], ['Big differences explained', 'Decisions given owners'], ['kind' => 'monthly', 'every' => 1], 'reviewing-the-monthly-management-accounts', false),
            'monthly-stock-count' => self::t('Monthly stock count', 'Count the stock', 'Count on the same day each month, before receiving new stock.', 2, ['Print or open the count sheet', 'Count every shelf', 'Recount big differences', 'Update the stock records'], ['Two people on the count', 'Differences explained'], ['kind' => 'monthly', 'every' => 1], 'monthly-stock-count', false),
            'quarterly-supplier-review' => self::t('Quarterly supplier review', 'Review the suppliers', 'Every three months: price, quality and delivery for each main supplier.', 10, ['List the main suppliers', 'Score price, quality and delivery', 'Ask for better terms where needed'], ['Late deliveries counted', 'At least one alternative for each key item'], ['kind' => 'monthly', 'every' => 3], 'reviewing-suppliers-every-quarter', false),
            'yearly-strategy-review' => self::t('Yearly strategy review', 'Run the yearly strategy review', 'Once a year: what worked, what did not, and the goals for next year.', 14, ['Look back at last year\'s goals', 'Agree next year\'s goals', 'Set the monthly check-ins'], ['Each goal is measurable', 'Each goal has an owner'], ['kind' => 'yearly', 'every' => 1], 'running-the-yearly-strategy-review', false),
            'yearly-insurance-review' => self::t('Yearly insurance review', 'Review the business insurance', 'A month before the policy renews.', 30, ['List what the business owns and does now', 'Check each cover against it', 'Get at least one other quote'], ['New equipment and vehicles added', 'Excess amounts understood'], ['kind' => 'yearly', 'every' => 1], 'getting-business-insurance', false),
        ];
    }

    /** @return array{name: string, title: string, description: string|null, priority: string, due_in_days: int|null, subtasks: list<string>, checklist: list<string>, recurrence: array{kind: string, every: int}|null, process: string|null, starter: bool}|null */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** The full rule RecurrenceEditor::set() takes, from a template's stored kind and interval. */
    public static function rule(array $recurrence): array
    {
        return ['kind' => (string) $recurrence['kind'], 'every' => (int) $recurrence['every'], 'days' => [], 'basis' => 'due_date', 'missed' => 'skip'];
    }

    /** A template row's line: "Repeats every week. 3 subtasks, 1 checklist line, due after 2 days". */
    public static function summary(?array $recurrence, int $subtasks, int $checklist, ?int $dueInDays): string
    {
        $repeats = self::describe($recurrence);
        $count = fn (int $n, string $one, string $many, string $none) => $n === 0 ? $none : $n.' '.($n === 1 ? $one : $many);
        $line = $count($subtasks, 'subtask', 'subtasks', 'No subtasks').', '.$count($checklist, 'checklist line', 'checklist lines', 'no checklist');

        if ($dueInDays) {
            $line .= ', due after '.$dueInDays.' '.($dueInDays === 1 ? 'day' : 'days');
        }

        return ($repeats ? $repeats.'. ' : '').$line;
    }

    /** Words for a stored rule: "Repeats every week", "Repeats every 3 months". */
    public static function describe(?array $recurrence): ?string
    {
        if (! $recurrence) {
            return null;
        }
        $unit = ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year'][$recurrence['kind']] ?? 'time';
        $every = (int) $recurrence['every'];

        return 'Repeats every '.($every === 1 ? $unit : $every.' '.$unit.'s');
    }

    /** @param  list<string>  $subtasks  @param  list<string>  $checklist  @param  array{kind: string, every: int}|null  $recurrence */
    private static function t(string $name, string $title, ?string $description, ?int $dueInDays, array $subtasks, array $checklist, ?array $recurrence, ?string $process, bool $starter): array
    {
        return ['name' => $name, 'title' => $title, 'description' => $description, 'priority' => 'medium', 'due_in_days' => $dueInDays, 'subtasks' => $subtasks, 'checklist' => $checklist, 'recurrence' => $recurrence, 'process' => $process, 'starter' => $starter];
    }
}
