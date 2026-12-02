<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\AuditLog;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** EA-4 (A-06): the audit log as a spreadsheet, with the same filters as the page. The download is itself recorded. */
class AuditExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        $team = $request->user()->currentTeam;
        abort_unless($team && $request->user()->hasTeamPermission($team, 'delete'), 403);

        $date = fn (string $name) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($name)) === 1 ? (string) $request->query($name) : '';
        $filters = [
            'action' => (string) $request->query('action', ''),
            'person' => (string) $request->query('person', ''),
            'from' => $date('from'),
            'to' => $date('to'),
            'search' => (string) $request->query('q', ''),
        ];

        AuditLog::record($team, 'exported', 'Downloaded the audit log as a spreadsheet');

        $query = AuditEvent::where('team_id', $team->id)->filtered($filters)->orderBy('id');

        // A cell that starts with = + - or @ is read as a formula by a spreadsheet: it is made text.
        $safe = fn (?string $value) => preg_match('/^[=+\-@\t\r]/', (string) $value) === 1 ? "'".$value : (string) $value;

        return response()->streamDownload(function () use ($query, $safe) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['When (UTC)', 'Who', 'What happened', 'Details', 'Address', 'Browser']);

            foreach ($query->lazyById(500) as $event) {
                fputcsv($out, [
                    $event->created_at->utc()->format('Y-m-d H:i:s'),
                    $safe($event->user_name ?? 'Scheduled job'),
                    $event->action,
                    $safe($event->what),
                    $event->ip,
                    $safe($event->agent),
                ]);
            }

            fclose($out);
        }, 'audit-log-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }
}
