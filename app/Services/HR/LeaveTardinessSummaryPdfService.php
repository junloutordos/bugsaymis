<?php

namespace App\Services\HR;

use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeaveTardinessSummaryPdfService
{
    public function render(Collection $rows, string $monthLabel, string $monthKey): StreamedResponse
    {
        throw new \RuntimeException('LeaveTardinessSummaryPdfService::render() is implemented in Task 3.');
    }
}
