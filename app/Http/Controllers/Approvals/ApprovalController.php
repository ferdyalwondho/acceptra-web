<?php

namespace App\Http\Controllers\Approvals;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ProfileController;
use App\Jobs\NotifyAdminsJob;
use App\Jobs\NotifyApproverTurnJob;
use App\Jobs\NotifyPartnerJob;
use App\Models\ApprovalStep;
use App\Models\Document;
use App\Models\InAppNotification;
use App\Models\Partner;
use App\Models\PunchlistVerification;
use App\Models\Signature;
use App\Models\User;
use App\Services\AtpStatusLabels;
use App\Services\AuditService;
use App\Services\ClusterApproverResolutionService;
use App\Services\DocumentQueryService;
use App\Services\PdfSignatureService;
use App\Support\SignatureImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ApprovalController extends Controller
{
    private const ADMIN_ROLES    = ['admin', 'super_admin'];
    private const APPROVER_ROLES = ['approver_ms_bo', 'approver_ms_bo_team', 'approver_ms_rts', 'approver_xls_rth_team', 'approver_xls_rth', 'approver_sme'];

    private const ROLE_LABELS = [
        'admin'                  => 'Admin Aviat',
        'approver_ms_bo'         => 'Approver MS BO',
        'approver_ms_bo_team'    => 'Approver MS BO Team',
        'approver_ms_rts'        => 'Approver MS RTS',
        'approver_xls_rth_team'  => 'Approver XLS RTH Team',
        'approver_xls_rth'       => 'Approver XLS RTH',
        'approver_sme'           => 'Approver SME',
    ];

    // GET /approvals
    public function index(Request $request): Response
    {
        $user = $request->user();

        abort_if(
            ! in_array($user->role, [...self::ADMIN_ROLES, ...self::APPROVER_ROLES]),
            403,
        );

        // The queue runs to a few hundred documents, so it is searched, filtered and
        // paginated server-side rather than rendered whole.
        $base = fn () => $this->queueScope(Document::query(), $user);

        $filtered = (new DocumentQueryService)->applyFilters(
            $base()->with(['partner', 'approvalSteps.approver']),
            $request,
            // Everyone here already sees only their own queue, so narrowing it further
            // by partner is safe for approvers too — unlike on the documents list.
            allowPartnerFilter: true,
        );

        // Oldest-first is how you work a backlog down; newest-first stays the default so
        // the page opens the way it always has.
        $dir = $request->input('sort') === 'oldest' ? 'asc' : 'desc';

        $approvals = $filtered
            ->orderByRaw("date_atp_submission {$dir} NULLS LAST")
            // Tie-breaker: many documents share a submission date, and without a stable
            // second key the same row can appear on two pages (or on neither).
            ->orderBy('id')
            ->paginate(24)
            ->withQueryString()
            ->through(fn (Document $doc) => $this->mapDocCard($doc));

        $queuedStatuses = $base()->distinct()->pluck('status_code');

        return Inertia::render('Approvals/Index', [
            'approvals' => $approvals,
            'filters'   => [
                'search'      => $request->input('search'),
                'status_code' => $request->input('status_code'),
                'partner_id'  => $request->input('partner_id'),
                'filter'      => $request->input('filter'),
                'sort'        => $dir === 'asc' ? 'oldest' : 'newest',
            ],
            // Only the partners and statuses actually present in this queue — a dropdown
            // full of options that match nothing is worse than no dropdown.
            'partners' => Partner::whereIn('id', $base()->distinct()->pluck('partner_id'))
                ->orderBy('name')
                ->get(['id', 'name']),
            'status_options' => $queuedStatuses
                ->sort()
                ->values()
                ->map(fn (string $code) => [
                    'value' => $code,
                    'label' => AtpStatusLabels::label($code) ?? $code,
                ]),
            // Counted with the other filters still applied, so the chip's number is what
            // clicking it actually returns.
            'urgent_count' => (new DocumentQueryService)
                ->applyFilters(
                    $base(),
                    $request->duplicate([...$request->query(), 'filter' => 'overdue']),
                    allowPartnerFilter: true,
                )
                ->count(),
        ]);
    }

    // GET /approvals/history
    public function history(Request $request): Response
    {
        $user = $request->user();

        abort_if(! in_array($user->role, self::APPROVER_ROLES), 403);

        $actionLabels = [
            'approved'                => 'Approved',
            'approved_with_punchlist' => 'Approved w/ Punchlist',
            'rejected'                => 'Rejected',
            'offline_approved'        => 'Approved',
            'skipped'                 => 'Skipped',
        ];

        $items = Document::with(['approvalSteps', 'punchlistVerifications'])
            ->whereHas('approvalSteps', fn ($q) =>
                $q->where('approver_id', $user->id)
                  ->whereIn('status', ['approved', 'approved_with_punchlist', 'rejected', 'offline_approved', 'skipped'])
            )
            ->orderByDesc('date_atp_submission')
            ->limit(100)
            ->get()
            ->map(function (Document $doc) use ($user, $actionLabels) {
                $myStep         = $doc->approvalSteps->firstWhere('approver_id', $user->id);
                $myVerification = $doc->punchlistVerifications->firstWhere('approver_id', $user->id);

                // A punchlist verification action supersedes the frozen ApprovalStep
                // status ('approved_with_punchlist' never changes once set) — reflect
                // what the approver actually did most recently instead of stale history.
                $myAction = match (true) {
                    $myVerification?->status === 'verified' => 'Punchlist Revision Verified',
                    $myVerification?->status === 'rejected' => 'Punchlist Revision Rejected',
                    $myVerification?->status === 'pending' && $doc->status_code === '15' => 'Punchlist Revision On Review',
                    default => $actionLabels[$myStep?->status] ?? $myStep?->status ?? '—',
                };
                $myDateRaw = match ($myVerification?->status) {
                    'verified' => $myVerification->verified_at,
                    'rejected' => $myVerification->updated_at,
                    default    => $myStep?->action_at,
                };

                return [
                    'id'         => $doc->id,
                    'uniqueId'   => $doc->unique_id,
                    'project'    => $doc->link_name ?? $doc->pt_index,
                    'sow'        => $doc->sow_name,
                    'statusCode' => $doc->status_code,
                    'myAction'   => $myAction,
                    'myDate'     => $myDateRaw?->format('d M Y') ?? '—',
                    'myDateSort' => $myDateRaw?->toISOString(),
                ];
            })
            ->values()
            ->all();

        return Inertia::render('Approvals/History', ['items' => $items]);
    }

    // GET /documents/{id}/approval
    public function show(Request $request, string $id): Response
    {
        $user     = $request->user();
        $document = Document::with([
            'partner',
            'approvalSteps.approver',
            'attachments',
            'punchlistVerifications.approver',
        ])->findOrFail($id);

        $this->authorizeApprovalAccess($user, $document);

        abort_if($document->routing_pending, 422, 'This document is awaiting routing completion. Please complete routing from the document page.');

        $activeStep      = $document->approvalSteps->firstWhere('is_active', true);
        $excelAttachment = $document->attachments->firstWhere('type', 'excel');

        // Show the previously-rejected PDF side by side only to the approver whose
        // level actually rejected it — not any other level in the chain. Also shown
        // to Admin reviewing a punchlist revision's L1 gate (status '17'), which
        // deliberately never sets previous_pdf_rejected_level.
        $showPreviousPdf = $document->previous_pdf_path
            && $activeStep
            && (
                (int) $document->previous_pdf_rejected_level === (int) $activeStep->level_order
                || ($document->status_code === '17' && $activeStep->level_order === 1)
            );

        $canAct     = false;
        $myStepDone = null;

        if (in_array($user->role, self::ADMIN_ROLES)) {
            $canAct = $activeStep !== null && $activeStep->level_order === 1;
        } else {
            $myStep = $document->approvalSteps->firstWhere('approver_id', $user->id);
            if ($myStep) {
                $canAct = (bool) $myStep->is_active;
                if (! $canAct && in_array($myStep->status, ['approved', 'approved_with_punchlist', 'rejected', 'offline_approved'])) {
                    $myStepDone = [
                        'status'          => $myStep->status,
                        'action_at'       => $myStep->action_at?->format('d M Y, H:i'),
                        'punchlist_notes' => $myStep->punchlist_notes,
                        'reject_reason'   => $myStep->reject_reason,
                        'evidence_url'    => $myStep->evidence_path
                            ? route('approvals.evidence', ['id' => $document->id, 'stepId' => $myStep->id])
                            : null,
                    ];
                }
            }
        }

        $steps = $document->approvalSteps->map(fn (ApprovalStep $s) => [
            'id'                => $s->id,
            'level'             => $s->level_order,
            'role'              => self::ROLE_LABELS[$s->role] ?? $s->role,
            'pic'               => $s->approver?->name,
            'date'              => $s->action_at?->format('d M Y'),
            'state'             => $this->stepState($s),
            'requiresSignature' => $s->requires_signature,
            'reason'            => $s->reject_reason,
        ])->values()->all();

        $doc = [
            'id'                => $document->id,
            'uniqueId'          => $document->unique_id,
            'project'           => $document->link_name ?? $document->pt_index,
            'sow'               => $document->sow_name,
            'statusCode'        => $document->status_code,
            'requiresSignature' => (bool) ($activeStep?->requires_signature ?? false),
        ];

        $activeSig = Signature::where('user_id', $user->id)
            ->where('is_active', true)
            ->first();

        $props = [
            'doc'                  => $doc,
            'steps'                => $steps,
            'can_act'              => $canAct,
            'my_step_done'         => $myStepDone,
            'user_signature_id'    => $activeSig?->id,
            'user_signature_url'   => $activeSig ? ProfileController::sigToDataUrl($activeSig->image_path) : null,
            'excel_attachment' => $excelAttachment ? [
                'id'                => $excelAttachment->id,
                'original_filename' => $excelAttachment->original_filename,
                'file_size_bytes'   => $excelAttachment->file_size_bytes,
            ] : null,
            'pdf_url'          => $document->original_pdf_path
                ? route('documents.pdf.named', [
                    'id'       => $document->id,
                    'filename' => PdfSignatureService::buildDownloadFilename($document),
                ])
                : null,
            'previous_pdf_url' => $showPreviousPdf
                ? route('documents.pdf.previous.named', [
                    'id'       => $document->id,
                    'filename' => PdfSignatureService::buildDownloadFilename($document, '_PREVIOUS'),
                ])
                : null,
            // Shown to every level throughout this rectification cycle (not just whoever
            // originally rejected it), so all reviewers know why the Partner had to revise.
            'previous_reject_reason' => $document->previous_pdf_rejected_level !== null
                ? $document->previous_reject_reason
                : null,
            'previous_reject_evidence_url' => ($document->previous_pdf_rejected_level !== null && $document->previous_reject_evidence_path)
                ? route('approvals.previous-reject-evidence', $document->id)
                : null,
            // Per-approver punchlist notes + evidence from the completed chain — surfaced
            // here so L1's sanity-check review of the Subcon's fix (status '17') isn't
            // reviewing blind. The underlying ApprovalStep rows are never deleted for the
            // punchlist flow (unlike a full reject, which rebuilds the whole chain), so this
            // reads straight off them rather than needing a separate snapshot.
            'punchlist_items' => $document->approvalSteps
                ->where('status', 'approved_with_punchlist')
                ->map(fn (ApprovalStep $s) => [
                    'level'        => $s->level_order,
                    'role'         => self::ROLE_LABELS[$s->role] ?? $s->role,
                    'notes'        => $s->punchlist_notes,
                    'evidence_url' => $s->evidence_path
                        ? route('approvals.evidence', ['id' => $document->id, 'stepId' => $s->id])
                        : null,
                ])->values()->all(),
        ];

        // Verify mode: status 15 + user has punchlist_verification for this doc
        if ($document->status_code === '15') {
            $myVerification = $document->punchlistVerifications
                ->firstWhere('approver_id', $user->id);

            if ($myVerification) {
                $myStep = $document->approvalSteps
                    ->firstWhere('id', $myVerification->approval_step_id);

                $revisionPdf = $document->attachments
                    ->where('type', 'punchlist_revision')
                    ->sortByDesc('created_at')
                    ->first();

                $props['mode'] = 'verify';
                // Verify mode always shows the pre-revision PDF side by side with the
                // revision, if one exists — unlike $showPreviousPdf above (which is scoped
                // to the reject-flow's L1 gate and requires an active step that doesn't
                // exist here, since the approval chain already finished before verification).
                $props['previous_pdf_url'] = $document->previous_pdf_path
                    ? route('documents.pdf.previous.named', [
                        'id'       => $document->id,
                        'filename' => PdfSignatureService::buildDownloadFilename($document, '_PREVIOUS'),
                    ])
                    : null;
                $props['my_punchlist'] = $myStep ? [
                    'notes'        => $myStep->punchlist_notes,
                    'created_at'   => $myStep->action_at?->toISOString(),
                    'evidence_url' => $myStep->evidence_path
                        ? route('approvals.evidence', ['id' => $document->id, 'stepId' => $myStep->id])
                        : null,
                ] : null;
                $props['punchlist_revision_pdf'] = $revisionPdf ? [
                    'url'         => route('attachments.download', [
                        'id'     => $document->id,
                        'att_id' => $revisionPdf->id,
                    ]),
                    'filename'    => $revisionPdf->original_filename,
                    'uploaded_at' => $revisionPdf->created_at->format('d M Y'),
                    'uploaded_by' => $revisionPdf->uploader?->name ?? 'Admin',
                ] : null;
                $props['all_verifications'] = $document->punchlistVerifications
                    ->map(fn (PunchlistVerification $v) => [
                        'approver_name' => $v->approver?->name ?? '—',
                        'status'        => $v->status,
                        'verified_at'   => $v->verified_at?->format('d M Y'),
                    ])->values()->all();
            }
        }

        return Inertia::render('Approvals/Screen', $props);
    }

    // POST /documents/{id}/approve
    public function approve(Request $request, string $id): RedirectResponse
    {
        $user     = $request->user();
        $document = Document::with('approvalSteps.approver')->findOrFail($id);

        $activeStep = $document->approvalSteps->firstWhere('is_active', true);
        abort_if(! $activeStep, 422, 'No active approval step.');

        $this->authorizeStepAction($user, $activeStep);

        $request->validate([
            'action'          => ['required', 'in:approve,approve_with_punchlist'],
            'punchlist_notes' => ['required_if:action,approve_with_punchlist', 'nullable', 'string'],
            'evidence_file'   => ['required_if:action,approve_with_punchlist', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'signature_id'    => ['nullable', 'uuid'],
            'signature_data'  => ['nullable', 'string'],
        ]);

        $action = $request->input('action');

        $evidencePath = null;
        $evidenceName = null;
        if ($request->hasFile('evidence_file')) {
            $evidenceFile = $request->file('evidence_file');
            $evidencePath = $evidenceFile->store('documents/approval-evidence');
            $evidenceName = $evidenceFile->getClientOriginalName();
        }

        $nextStep               = null;
        $routingPendingTriggered = false;

        DB::transaction(function () use ($user, $document, $activeStep, $action, $request, $evidencePath, $evidenceName, &$nextStep, &$routingPendingTriggered) {
            // Resolve signature: use existing ID, or save new base64 data
            $signatureId = $request->input('signature_id');
            if (! $signatureId && $request->filled('signature_data')) {
                $dataUrl = $request->input('signature_data');
                if (str_starts_with($dataUrl, 'data:image/')) {
                    $decoded = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), strict: true);
                    if ($decoded !== false) {
                        // Re-encode to a clean baseline PNG where GD can decode it;
                        // otherwise keep the original bytes but under an extension
                        // matching the real content, so the stamper never gets a
                        // JPEG named ".png" (which FPDF rejects mid-overlay).
                        try {
                            ['bytes' => $bytes, 'ext' => $ext] = SignatureImage::normalizeWithExtension($decoded);
                        } catch (\InvalidArgumentException) {
                            abort(422, 'Format tanda tangan tidak didukung.');
                        }
                        $fileToken = (string) Str::uuid7();
                        $path      = "signatures/{$user->id}/{$fileToken}.{$ext}";
                        Storage::put($path, $bytes);
                        Signature::where('user_id', $user->id)->update(['is_active' => false]);
                        $sig         = Signature::create(['user_id' => $user->id, 'image_path' => $path, 'is_active' => true]);
                        $signatureId = $sig->id;
                    }
                }
            }

            $activeStep->update([
                'status'                      => $action === 'approve' ? 'approved' : 'approved_with_punchlist',
                'punchlist_notes'             => $action === 'approve_with_punchlist' ? $request->input('punchlist_notes') : null,
                'evidence_path'               => $evidencePath,
                'evidence_original_filename'  => $evidenceName,
                'action_at'                   => now(),
                'is_active'                   => false,
                'signature_id'                => $signatureId,
                'approver_id'                 => $activeStep->approver_id ?? $user->id,
            ]);

            // Every approve changes the signature and/or status_code (both get stamped
            // onto the final PDF) — invalidate the cache so /documents/{id}/pdf regenerates.
            $document->update(['final_pdf_path' => null]);

            // Find next pending step
            $nextStep = $document->approvalSteps()
                ->where('level_order', '>', $activeStep->level_order)
                ->where('status', 'pending')
                ->orderBy('level_order')
                ->first();

            if ($document->status_code === '17' && $activeStep->level_order === 1) {
                // L1 gate for a Subcon-uploaded punchlist revision — a sanity check only,
                // not a resume of the frozen L2-L4 chain. Once approved, the document
                // moves straight to placement for the new PDF (reusing the same
                // routing_pending/RoutingPanel machinery as the reject-flow's L1 gate).
                $document->update(['status_code' => '14', 'routing_pending' => true]);
                $routingPendingTriggered = true;
            } elseif ($nextStep) {
                // The whole chain restarts from L1 after any rejection (BR: reject never
                // resumes mid-chain), so every level reached during that restart is a
                // "Done Rectification" re-review, not a first-time look — regardless of
                // which specific level originally rejected it.
                $isRectificationCycle = $document->previous_pdf_rejected_level !== null;
                $advanceCode = $isRectificationCycle
                    ? str_pad($nextStep->level_order * 3, 2, '0', STR_PAD_LEFT)
                    : str_pad(($nextStep->level_order - 1) * 3 + 1, 2, '0', STR_PAD_LEFT);

                // Signature placement is a per-PDF (not per-level) concern — redo it the first
                // time any step tries to go active after the PDF changed, regardless of which
                // level that is; once Admin completes routing this stays clear for the rest of
                // the chain in the same cycle.
                $needsPlacementRedo = ($document->template_snapshot['placement']['status'] ?? 'pending') !== 'manual';

                if ($nextStep->approver_id === null) {
                    // Partner-submitted document reaching the next level for the first time —
                    // no PIC was assigned at creation. Resolve L2-L4 approvers from the document's
                    // cluster right now, inside this same transaction, so this action either fully
                    // succeeds (L1 approved + PICs assigned) or fails atomically — if the mapping
                    // is incomplete, throwing here rolls back the L1 status change above too, so
                    // the step stays exactly as it was ('pending'/is_active=true) and re-actionable.
                    $levels = $document->approvalSteps->where('level_order', '>', 1);
                    [$resolved, $missing] = ClusterApproverResolutionService::resolveForLevels(
                        $document->cluster_zone,
                        $levels->map(fn (ApprovalStep $s) => (object) ['level_order' => $s->level_order, 'role' => $s->role]),
                    );

                    if (! empty($missing)) {
                        $missingLabels = collect($missing)
                            ->map(fn ($role, $lvl) => "L{$lvl} (" . (self::ROLE_LABELS[$role] ?? $role) . ')')
                            ->implode(', ');

                        throw ValidationException::withMessages([
                            'cluster_zone' => ["Cluster '{$document->cluster_zone}' belum punya PIC untuk: {$missingLabels}. Lengkapi dulu lewat menu Users, lalu approve L1 lagi."],
                        ]);
                    }

                    foreach ($levels as $step) {
                        $step->update(['approver_id' => $resolved[$step->level_order]]);
                    }

                    // is_active stays false until the Admin finishes signature placement via
                    // "complete routing" — routing_pending now purely means "placement pending",
                    // since PICs are already resolved and assigned above.
                    $document->update(['status_code' => $advanceCode, 'routing_pending' => true]);
                    $routingPendingTriggered = true;
                } elseif ($needsPlacementRedo) {
                    // PICs already assigned — only signature placement needs redoing before
                    // this (previously rejected, now revised) level goes live.
                    $document->update(['status_code' => $advanceCode, 'routing_pending' => true]);
                    $routingPendingTriggered = true;
                } else {
                    $nextStep->update(['is_active' => true]);
                    $document->update(['status_code' => $advanceCode]);
                }
            } else {
                // Last approver — check for any punchlist across all steps
                $punchlistSteps = $document->approvalSteps()
                    ->where('status', 'approved_with_punchlist')
                    ->get();

                if ($punchlistSteps->isNotEmpty()) {
                    $aggregated = $punchlistSteps
                        ->pluck('punchlist_notes')
                        ->filter()
                        ->implode("\n\n");

                    $document->update([
                        'status_code'       => '14',
                        'date_atp_approved' => today(),
                        'atp_punchlist'     => $aggregated,
                    ]);

                    foreach ($punchlistSteps as $step) {
                        PunchlistVerification::create([
                            'document_id'      => $document->id,
                            'approval_step_id' => $step->id,
                            'approver_id'      => $step->approver_id,
                            'status'           => 'pending',
                        ]);
                    }
                } else {
                    $document->update([
                        'status_code'       => '13',
                        'date_atp_approved' => today(),
                    ]);
                }
            }

            $eventName = $action === 'approve_with_punchlist'
                ? 'step.approved_with_punchlist'
                : 'step.approved';

            $description = $action === 'approve_with_punchlist'
                ? "Step L{$activeStep->level_order} approved with punchlist by {$user->name}: {$request->input('punchlist_notes')}"
                : "Step L{$activeStep->level_order} approved by {$user->name}";

            AuditService::log(
                $document->id,
                $eventName,
                $description,
                ['level' => $activeStep->level_order],
                $user->id,
            );
        });

        // Mark related in-app notifications as read
        InAppNotification::where('user_id', $user->id)
            ->where('document_id', $id)
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now()]);

        // Dispatch notifications outside transaction
        if ($routingPendingTriggered) {
            NotifyAdminsJob::dispatch($document->fresh(), 'routing_needed');
        } elseif ($nextStep) {
            NotifyApproverTurnJob::dispatch($document->fresh(), $nextStep);
        } else {
            NotifyAdminsJob::dispatch($document->fresh(), 'flow_completed');
        }

        $flash = match (true) {
            $routingPendingTriggered && $document->fresh()->status_code === '14' => 'Punchlist revision approved. Signature placement is needed before verification can proceed.',
            $routingPendingTriggered => 'L1 approved. This document needs approver routing (L2–L4) assigned before it can proceed.',
            $nextStep !== null => 'Approval recorded. Next approver has been notified.',
            $document->fresh()->status_code === '14' => 'ATP Done with Punchlist. Admin can now upload the revised document.',
            default => 'All approvals complete. Document is now ATP Done.',
        };

        if ($routingPendingTriggered) {
            return redirect()->route('documents.show', $document->id)->with('success', $flash);
        }

        return redirect()->route('approvals.index')->with('success', $flash);
    }

    // POST /documents/{id}/reject
    public function reject(Request $request, string $id): RedirectResponse
    {
        $user     = $request->user();
        $document = Document::with('approvalSteps')->findOrFail($id);

        $activeStep = $document->approvalSteps->firstWhere('is_active', true);
        abort_if(! $activeStep, 422, 'No active approval step.');

        $this->authorizeStepAction($user, $activeStep);

        $request->validate([
            'reject_reason' => ['required', 'string'],
            'evidence_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $evidenceFile = $request->file('evidence_file');
        $evidencePath = $evidenceFile->store('documents/approval-evidence');
        $evidenceName = $evidenceFile->getClientOriginalName();

        $isL1Gate          = false;
        $isPunchlistL1Gate = false;

        DB::transaction(function () use ($user, $document, $activeStep, $request, $evidencePath, $evidenceName, &$isL1Gate, &$isPunchlistL1Gate) {
            $activeStep->update([
                'status'                      => 'rejected',
                'reject_reason'               => $request->input('reject_reason'),
                'evidence_path'               => $evidencePath,
                'evidence_original_filename'  => $evidenceName,
                'action_at'                   => now(),
                'is_active'                   => false,
                'approver_id'                 => $activeStep->approver_id ?? $user->id,
            ]);

            // Rejecting the L1 gate of a Subcon-uploaded punchlist revision is a distinct
            // case from the reject-flow's own L1 gate below — it must never fall through to
            // that branch (which reads previous_pdf_rejected_level, reserved for reject-flow
            // semantics only) and simply reverts to '14' so the Subcon can re-upload.
            $isPunchlistL1Gate = $activeStep->level_order === 1 && $document->status_code === '17';

            if ($isPunchlistL1Gate) {
                $document->update(['status_code' => '14', 'final_pdf_path' => null]);

                AuditService::log(
                    $document->id,
                    'step.rejected',
                    "Punchlist revision rejected at L1 review by {$user->name}: {$request->input('reject_reason')}. Subcon must re-upload.",
                    ['level' => $activeStep->level_order],
                    $user->id,
                );

                return;
            }

            // Rejecting L1's re-review gate (a Partner's revision of a document rejected at
            // a higher level) reverts to THAT level's rejection code, not L1's own '02' — so
            // the memory of "L{n} actually needs to review this" isn't lost. L1 rejecting its
            // own genuine first-time review (previous_pdf_rejected_level null or ===1) behaves
            // exactly as before.
            $isL1Gate    = $activeStep->level_order === 1 && ($document->previous_pdf_rejected_level ?? 1) > 1;
            $rejectLevel = $isL1Gate ? $document->previous_pdf_rejected_level : $activeStep->level_order;
            $rejectCode  = str_pad($rejectLevel * 3 - 1, 2, '0', STR_PAD_LEFT);

            $document->update(['status_code' => $rejectCode, 'final_pdf_path' => null]);

            AuditService::log(
                $document->id,
                'step.rejected',
                $isL1Gate
                    ? "Revision rejected at L1 review by {$user->name}: {$request->input('reject_reason')}. Reverting to L{$rejectLevel} rejected — Partner must resubmit."
                    : "Step L{$activeStep->level_order} rejected by {$user->name}: {$request->input('reject_reason')}",
                ['level' => $activeStep->level_order],
                $user->id,
            );
        });

        // Mark related in-app notifications as read
        InAppNotification::where('user_id', $user->id)
            ->where('document_id', $id)
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now()]);

        if ($isPunchlistL1Gate || $isL1Gate) {
            NotifyPartnerJob::dispatch($document->fresh(), 'rejected_for_revision');
        } else {
            NotifyAdminsJob::dispatch($document->fresh(), 'rejected');
        }

        if ($isPunchlistL1Gate) {
            return redirect()->route('approvals.index')
                ->with('success', 'Punchlist revision rejected. The Subcon has been notified to re-upload.');
        }

        return redirect()->route('approvals.index')
            ->with('success', $isL1Gate
                ? 'Revision rejected. The Partner has been notified to resubmit.'
                : 'Revision rejected. Admin Aviat has been notified.');
    }

    // GET /documents/{id}/approval-steps/{stepId}/evidence
    public function downloadEvidence(Request $request, string $documentId, string $stepId)
    {
        $user     = $request->user();
        $document = Document::with('approvalSteps')->findOrFail($documentId);
        $step     = $document->approvalSteps->firstWhere('id', $stepId);

        abort_if(! $step, 404);
        $this->authorizeEvidenceAccess($user, $document);

        abort_if(! $step->evidence_path || ! Storage::exists($step->evidence_path), 404, 'Evidence file not found.');

        return Storage::response($step->evidence_path, $step->evidence_original_filename ?? 'evidence');
    }

    // The evidence for a previous rejection cycle is kept on the Document itself (the
    // ApprovalStep row that originally held it gets deleted when the chain is rebuilt for
    // resubmission), so it's served by document id rather than by step id.
    public function downloadPreviousRejectEvidence(Request $request, string $documentId)
    {
        $user     = $request->user();
        $document = Document::findOrFail($documentId);

        $this->authorizeEvidenceAccess($user, $document);

        abort_if(
            ! $document->previous_reject_evidence_path || ! Storage::exists($document->previous_reject_evidence_path),
            404,
            'Evidence file not found.'
        );

        return Storage::response($document->previous_reject_evidence_path, $document->previous_reject_evidence_filename ?? 'evidence');
    }

    private function authorizeEvidenceAccess(object $user, Document $document): void
    {
        if (in_array($user->role, [...self::ADMIN_ROLES, 'viewer'])) {
            return;
        }

        if ($user->role === 'partner') {
            abort_if(! $document->accessibleByPartner($user), 403);
            return;
        }

        if (in_array($user->role, self::APPROVER_ROLES)) {
            $isInvolved = $document->approvalSteps->contains(fn ($step) => $step->approver_id === $user->id);
            abort_if(! $isInvolved, 403);
            return;
        }

        abort(403);
    }

    private function authorizeApprovalAccess(object $user, Document $document): void
    {
        if (in_array($user->role, self::ADMIN_ROLES)) {
            return;
        }

        if (in_array($user->role, self::APPROVER_ROLES)) {
            $isInvolved = $document->approvalSteps
                ->contains(fn ($step) => $step->approver_id === $user->id);

            // Also allow if user has a punchlist_verification (for verify mode)
            $hasPunchlistRecord = $document->punchlistVerifications
                ->contains(fn ($v) => $v->approver_id === $user->id);

            abort_if(! $isInvolved && ! $hasPunchlistRecord, 403);
            return;
        }

        abort(403);
    }

    private function authorizeStepAction(object $user, ApprovalStep $step): void
    {
        // Admin/Super Admin can act on L1 steps (approver_id = null)
        if (in_array($user->role, self::ADMIN_ROLES) && $step->level_order === 1) {
            return;
        }

        // Approver can only act on their own assigned step
        abort_if($step->approver_id !== $user->id, 403, 'Not your approval step.');
    }

    /**
     * Restrict a document query to what this user has to act on right now.
     */
    private function queueScope(Builder $query, User $user): Builder
    {
        if (in_array($user->role, self::ADMIN_ROLES)) {
            return $query->where(function (Builder $q) {
                $q->whereHas('approvalSteps', fn ($sq) =>
                        $sq->where('level_order', 1)
                           ->where('is_active', true)
                           ->whereNull('approver_id')
                    )
                    ->orWhere('routing_pending', true);
            });
        }

        // An approver's queue includes both their active approval step AND any
        // pending punchlist verification — the latter has no active ApprovalStep
        // (the approval chain already finished), so it needs its own clause here
        // or it silently never appears in the list. A PunchlistVerification row
        // stays 'pending' through the whole '14' (awaiting upload) AND '15'
        // (awaiting verification) window, so it must also be scoped to '15' —
        // otherwise a not-yet-actionable '14' document wrongly shows up here too.
        return $query->where(function (Builder $q) use ($user) {
            $q->whereHas('approvalSteps', fn ($sq) =>
                    $sq->where('approver_id', $user->id)
                       ->where('is_active', true)
                )
                ->orWhere(function (Builder $oq) use ($user) {
                    $oq->where('status_code', '15')
                        ->whereHas('punchlistVerifications', fn ($pq) =>
                            $pq->where('approver_id', $user->id)
                               ->where('status', 'pending')
                        );
                });
        });
    }

    private function mapDocCard(Document $doc): array
    {
        $step = $doc->approvalSteps->firstWhere('is_active', true);

        return [
            'id'          => $doc->id,
            'uniqueId'    => $doc->unique_id,
            'project'     => $doc->link_name ?? $doc->pt_index,
            'sow'         => $doc->sow_name,
            'partner'     => $doc->partner?->name,
            'statusCode'  => $doc->status_code,
            'needsRouting' => (bool) $doc->routing_pending,
            'activeStep'  => $step
                ? 'L' . $step->level_order . ' — ' . (self::ROLE_LABELS[$step->role] ?? $step->role)
                : ($doc->routing_pending
                    ? 'Awaiting Routing (L2–L4)'
                    : ($doc->status_code === '15' ? 'Punchlist Verification' : null)),
            'submittedAt' => $doc->date_atp_submission
                ? $doc->date_atp_submission->format('d M Y')
                : $doc->created_at->format('d M Y'),
            // How long this step has sat untouched — same clock the "overdue" filter uses,
            // so a card flagged here is one the "Mendesak" chip would also surface.
            'waitingDays' => $step && $step->status === 'pending'
                ? (int) $step->updated_at->diffInDays(now())
                : null,
            'approvers'   => $doc->approvalSteps
                ->whereNotNull('approver_id')
                ->map(fn (ApprovalStep $s) => $s->approver)
                ->filter()
                ->map(fn ($u) => ['name' => $u->name, 'initials' => $u->initials])
                ->values()
                ->all(),
        ];
    }

    private function stepState(ApprovalStep $s): string
    {
        if (in_array($s->status, ['approved', 'approved_with_punchlist', 'offline_approved', 'skipped'])) {
            return 'done';
        }
        if ($s->status === 'rejected') {
            return 'rejected';
        }
        if ($s->is_active) {
            return 'active';
        }
        return 'pending';
    }
}
