<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Font;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DocumentExcelExport
{
    private const HEADINGS = [
        'Unique ID', 'PT Index', 'Project Code', 'Link ID', 'SOW', 'Partner',
        'Submitted At', 'Status Overall',
        'L1 Status', 'L1 Approver', 'L1 Date', 'L1 Notes',
        'L2 Status', 'L2 Approver', 'L2 Date', 'L2 Notes',
        'L3 Status', 'L3 Approver', 'L3 Date', 'L3 Notes',
        'L4 Status', 'L4 Approver', 'L4 Date', 'L4 Notes',
    ];

    /**
     * Stream an .xlsx to PHP output using chunked Eloquent query.
     * The caller is responsible for setting response headers.
     */
    public function stream(Builder $query): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Documents');

        // Write header row
        $sheet->fromArray(self::HEADINGS, null, 'A1');

        // Style header row
        $headerStyle = [
            'font'    => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A5F']],
        ];
        $sheet->getStyle('A1:X1')->applyFromArray($headerStyle);

        // Auto-width for all columns
        foreach (range('A', 'X') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Write data rows using Eloquent chunk to avoid loading all into memory
        $rowIndex = 2;
        $query
            ->with(['partner', 'approvalSteps.approver', 'punchlistVerifications'])
            ->chunk(500, function ($documents) use ($sheet, &$rowIndex) {
                foreach ($documents as $doc) {
                    $steps         = $doc->approvalSteps->keyBy('level_order');
                    $verifications = $doc->punchlistVerifications->keyBy('approval_step_id');

                    $row = [
                        $doc->unique_id,
                        $doc->pt_index,
                        $doc->project_code,
                        $doc->link_id,
                        $doc->sow_name,
                        $doc->partner?->name,
                        $doc->date_atp_submission?->format('d M Y') ?? $doc->created_at->format('d M Y'),
                        AtpStatusLabels::label($doc->status_code) ?? $doc->status_code,
                    ];

                    // L1–L4 — Status / Approver / Date / Notes per level
                    foreach ([1, 2, 3, 4] as $level) {
                        $step         = $steps->get($level);
                        $verification = $step ? $verifications->get($step->id) : null;

                        // A punchlist verification action supersedes the frozen
                        // ApprovalStep status ('approved_with_punchlist' never changes
                        // once set) — same override ApprovalController::history applies,
                        // otherwise the export keeps showing the pre-verification status.
                        $status = match (true) {
                            $verification?->status === 'verified' => 'Punchlist Revision Verified',
                            $verification?->status === 'rejected' => 'Punchlist Revision Rejected',
                            $verification?->status === 'pending' && $doc->status_code === '15' => 'Punchlist Revision On Review',
                            default => $step?->status,
                        };

                        $row[] = $status;
                        $row[] = $step?->approver?->name ?? $step?->offline_approver_name;
                        $row[] = $step?->action_at?->format('d M Y') ?? $step?->offline_date?->format('d M Y');
                        $row[] = $step?->status === 'rejected' ? $step?->reject_reason : $step?->punchlist_notes;
                    }

                    $sheet->fromArray($row, null, "A{$rowIndex}");
                    $rowIndex++;
                }
            });

        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
    }
}
