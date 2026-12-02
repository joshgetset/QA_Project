<?php

namespace App\Http\Controllers;

use App\Models\QualityFormDocument;
use App\Models\QualityFormDownloadRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class QualityFormDownloadRequestController extends Controller
{
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'document_id' => ['required', 'integer', 'exists:quality_form_documents,id'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $document = QualityFormDocument::findOrFail($validated['document_id']);

        if ($request->user()->canManageQualityForms()) {
            $message = 'QF managers can download forms directly.';
            return $request->expectsJson()
                ? response()->json(['message' => $message], 403)
                : to_route('quality-forms')->with('role_access_message', $message);
        }

        $downloadRequest = QualityFormDownloadRequest::firstOrNew([
            'user_id' => $request->user()->id,
            'quality_form_document_id' => $document->id,
        ]);
        $downloadRequest->reason = $validated['reason'];

        if ($downloadRequest->status === 'approved') {
            $message = 'This form already has download approval.';
            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : to_route('quality-forms')->with('download_request_status', $message);
        }

        if ($downloadRequest->status !== 'pending') {
            $downloadRequest->status = 'pending';
            $downloadRequest->reviewed_by = null;
            $downloadRequest->reviewed_at = null;
        } elseif ($downloadRequest->exists) {
            $message = 'Your request is already waiting for DIO approval.';
            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : to_route('quality-forms')->with('download_request_status', $message);
        }

        $downloadRequest->save();

        $message = 'Your request was sent to the Document Information Officer for approval.';
        return $request->expectsJson()
            ? response()->json(['message' => $message], 201)
            : to_route('quality-forms')->with('download_request_submitted', $message);
    }

    public function updateStatus(Request $request, QualityFormDownloadRequest $qualityFormDownloadRequest): RedirectResponse
    {
        abort_unless($request->user()->canManageQualityForms(), 403);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(['approved', 'declined'])],
        ]);

        $qualityFormDownloadRequest->update([
            'status' => $validated['status'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return to_route('quality-forms.requests')->with('status', 'Download request status updated.');
    }
}
