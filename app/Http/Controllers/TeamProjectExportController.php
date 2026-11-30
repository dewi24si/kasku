<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Export\TeamProjectWorkbook;
use App\Services\Reimburse\TeamProjectReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TeamProjectExportController extends Controller
{
    /**
     * Rekap Excel satu proyek tim (sheet Ringkasan + satu sheet EXPENSE per anggota). Hanya super admin, hanya proyek tim.
     */
    public function excel(Request $request, Project $project): StreamedResponse
    {
        Gate::authorize('viewTeamReport', $project);

        $validated = $request->validate([
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
        ], [], [
            'dari' => 'tanggal mulai',
            'sampai' => 'tanggal akhir',
        ]);

        $report = TeamProjectReport::for(
            $project,
            filled($validated['dari'] ?? null) ? Carbon::createFromFormat('Y-m-d', $validated['dari']) : null,
            filled($validated['sampai'] ?? null) ? Carbon::createFromFormat('Y-m-d', $validated['sampai']) : null,
        );

        $workbook = new TeamProjectWorkbook($report);

        return $workbook->build()->download($workbook->fileName());
    }
}
