<?php

namespace App\Services\Rewards;

use App\Models\PraiseNomination;
use Illuminate\Support\Facades\Storage;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class PraisePdfService
{
    public function __construct(private PraiseScoringService $scoring)
    {
    }

    public function generate(PraiseNomination $nomination): string
    {
        $nomination->loadMissing(['awardType.criteria', 'nominee', 'nominator']);

        $html = view('rewards.praise.pdf', [
            'nomination' => $nomination,
            'criterionAverages' => $this->scoring->criterionAverages($nomination),
            'weightedTotal' => $this->scoring->weightedTotal($nomination),
        ])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 18,
            'margin_right' => 18,
            'margin_top' => 18,
            'margin_bottom' => 18,
            'tempDir' => sys_get_temp_dir(),
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'],
            'fontDir' => (new ConfigVariables)->getDefaults()['fontDir'],
        ]);

        $mpdf->SetTitle($nomination->awardType->name . ' — Nomination #' . $nomination->id);
        $mpdf->WriteHTML($html);

        $content = $mpdf->Output('', 'S');
        $path = "rewards/praise/{$nomination->id}/nomination_{$nomination->id}.pdf";
        Storage::disk('s3')->put($path, $content, ['ContentType' => 'application/pdf']);

        $nomination->update(['pdf_path' => $path]);

        return $path;
    }
}
