<?php

namespace App\Http\Controllers;

use App\Services\AnalyticsReportService;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsExportController extends Controller
{
    public function __invoke(Request $request, AnalyticsReportService $reports): StreamedResponse
    {
        $reports->authorize($request->user(), true);
        $data = $request->validate(['from' => ['required', 'string'], 'to' => ['required', 'string']]);
        $rows = $reports->rows($request->user(), $data['from'], $data['to']);
        app(AuditLogger::class)->record('analytics_aggregates_exported');

        return response()->streamDownload(function () use ($rows): void {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['date_utc', 'metric', 'public_subject_type', 'public_subject_id', 'method', 'locale', 'count'], escape: '');
            foreach ($rows as $row) {
                // Only server-owned vocabulary, numeric IDs and suppressed aggregate counts. No titles/addresses.
                fputcsv($file, [$row['date'], $row['code'], $row['subject'], $row['id'] ?: '', $row['method'], $row['locale'], $row['count'] ?? 'suppressed'], escape: '');
            }
            fclose($file);
        }, 'analytics.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
