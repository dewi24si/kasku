<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Reimbursement;
use App\Services\Export\ExpenseWorkbook;
use App\Services\Export\ReimburseWorkbook;
use App\Services\Reimburse\ReimbursementReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReimbursementExportController extends Controller
{
    /**
     * Laporan reimburse satu pengajuan dalam PDF, siap diserahkan ke kantor. Kepala laporan selalu memakai data
     * pemilik pengajuan, juga saat diunduh super admin untuk proyek tim.
     */
    public function pdf(Reimbursement $reimbursement): Response
    {
        Gate::authorize('view', $reimbursement);

        $report = ReimbursementReport::for($reimbursement);

        return Pdf::loadView('exports.reimbursement-pdf', [
            'report' => $report,
            'user' => $reimbursement->user,
            'generatedAt' => Carbon::now(),
        ])
            ->setPaper('a4')
            ->download($report->fileBaseName().'.pdf');
    }

    /**
     * Excel satu pengajuan dalam format EXPENSE kantor (satu sheet per proyek).
     */
    public function excel(Reimbursement $reimbursement): StreamedResponse
    {
        Gate::authorize('view', $reimbursement);

        $workbook = new ExpenseWorkbook(ReimbursementReport::for($reimbursement));

        return $workbook->build()->download($workbook->fileName());
    }

    /**
     * Excel rekap satu proyek atau semua proyek pada rentang tanggal.
     */
    public function projectExcel(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', Project::class);

        $validated = $request->validate([
            'project_id' => ['nullable', 'integer'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ], [], [
            'project_id' => 'proyek',
            'start_date' => 'tanggal mulai',
            'end_date' => 'tanggal akhir',
        ]);

        $project = null;

        if (filled($validated['project_id'] ?? null)) {
            $project = Project::query()->findOrFail($validated['project_id']);
            Gate::authorize('view', $project);
        }

        $startDate = Carbon::createFromFormat('Y-m-d', $validated['start_date'])->startOfDay();
        $endDate = Carbon::createFromFormat('Y-m-d', $validated['end_date'])->startOfDay();
        $label = $project ? Str::slug($project->name) : 'Semua-Proyek';

        return ReimburseWorkbook::forRange($request->user(), $project, $startDate, $endDate)
            ->build()
            ->download('Kasku-Reimburse-'.$label.'-'.$startDate->format('Y-m').'.xlsx');
    }
}
