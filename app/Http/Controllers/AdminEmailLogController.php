<?php

namespace App\Http\Controllers;

use App\Models\OutboundEmailLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminEmailLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:254'],
            'period' => ['nullable', 'string', Rule::in(['15d', '30d', '90d', 'all'])],
            'status' => ['nullable', 'string', Rule::in(['all', ...OutboundEmailLog::STATUSES])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = OutboundEmailLog::query()
            ->with('event:id,title')
            ->select([
                'id',
                'event_id',
                'recipient',
                'subject',
                'email_type',
                'status',
                'queued_at',
                'sent_at',
                'last_event_at',
                'created_at',
            ]);

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $query->where('recipient', 'like', '%'.$search.'%');
        }

        $period = $validated['period'] ?? '15d';
        if ($period !== 'all') {
            $days = (int) rtrim($period, 'd');
            $query->whereRaw('COALESCE(sent_at, queued_at, created_at) >= ?', [now()->subDays($days)->startOfDay()]);
        }

        $status = $validated['status'] ?? 'all';
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $logs = $query
            ->orderByRaw('COALESCE(last_event_at, sent_at, queued_at, created_at) DESC')
            ->paginate($validated['per_page'] ?? 25)
            ->through(fn (OutboundEmailLog $log): array => [
                'id' => $log->id,
                'recipient' => $log->recipient,
                'subject' => $log->subject,
                'email_type' => $log->email_type,
                'status' => $log->status,
                'event_title' => $log->event?->title,
                'queued_at' => $log->queued_at,
                'sent_at' => $log->sent_at,
                'last_event_at' => $log->last_event_at,
            ]);

        return response()->json($logs);
    }
}
