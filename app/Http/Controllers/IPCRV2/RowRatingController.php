<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Services\IPCRV2\Rating\RowRatingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Rating by a row's own rater. No role gate beyond seeing IPCRs: the row says who may act on it. */
class RowRatingController extends Controller
{
    public function __construct(private RowRatingService $rating) {}

    public function rate(Request $request, string $type, int $item)
    {
        $row = $this->row($type, $item);
        $this->rating->assertRater($request->user(), $row);

        $data = $request->validate([
            'na_columns' => 'nullable|array',
            'na_columns.*' => 'string',
            'remarks' => 'nullable|string|max:1000',
        ]);
        $scores = $request->validate(array_fill_keys(
            array_map(fn ($c) => "{$c}_rating", $this->rating->toScore($row, $data['na_columns'] ?? [])),
            'required|integer|min:1|max:5',
        ));

        $this->rating->rate($request->user(), $row, $scores, $data['na_columns'] ?? [], $data['remarks'] ?? null);

        return back()->with('success', 'Rating saved.');
    }

    public function requestNa(Request $request, string $type, int $item)
    {
        $data = $request->validate(['reason' => 'required|string|max:1000']);
        $this->rating->requestNa($request->user(), $this->row($type, $item), $data['reason']);

        return back()->with('success', 'Marked not applicable. The Division Chief has to confirm it.');
    }

    public function withdrawNa(Request $request, string $type, int $item)
    {
        $this->rating->withdrawNa($request->user(), $this->row($type, $item));

        return back()->with('success', 'Not applicable withdrawn.');
    }

    public function confirmNa(Request $request, string $type, int $item)
    {
        $this->rating->confirmNa($request->user(), $this->row($type, $item));

        return back()->with('success', 'Confirmed as not applicable.');
    }

    private function row(string $type, int $id): Model
    {
        return $type === 'core' ? IpcrV2CoreItem::findOrFail($id) : IpcrV2SupportItem::findOrFail($id);
    }
}
