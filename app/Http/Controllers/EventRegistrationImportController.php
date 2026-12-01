<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\AttendeeCsvImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PDOException;

class EventRegistrationImportController extends Controller
{
    public function preview(Request $request, Event $event, AttendeeCsvImportService $service): JsonResponse
    {
        return $this->process($request, $event, $service, import: false);
    }

    public function store(Request $request, Event $event, AttendeeCsvImportService $service): JsonResponse
    {
        return $this->process($request, $event, $service, import: true);
    }

    private function process(Request $request, Event $event, AttendeeCsvImportService $service, bool $import): JsonResponse
    {
        $ownerId = $request->user()->id;
        abort_unless($event->created_by === $ownerId, 404);

        $payload = $request->validate([
            'rows' => ['required', 'array', 'list', 'max:2500'],
            'shared_answers' => ['present', 'array', 'list'],
        ]);

        try {
            $data = $import
                ? $service->import($event, $ownerId, $payload['rows'], $payload['shared_answers'])
                : $service->preview($event, $payload['rows'], $payload['shared_answers']);
        } catch (PDOException $exception) {
            // The SQL exception can embed submitted answers and registration credentials.
            Log::error('Attendee CSV import database operation failed.', [
                'operation' => $import ? 'import' : 'preview',
                'sqlstate' => $exception->getCode(),
            ]);

            return response()->json(['message' => 'The attendee CSV could not be processed. Please try again.'], 500);
        }

        return response()->json(['data' => $data]);
    }
}
