<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Member;
use App\Services\DirectoryImportService;
use App\Services\SpreadsheetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DirectorySpreadsheetController extends Controller
{
    public function __construct(private readonly SpreadsheetService $sheets, private readonly DirectoryImportService $imports)
    {
    }

    public function memberTemplate(): StreamedResponse
    {
        return $this->sheets->download(SpreadsheetService::MEMBER_COLUMNS, [], 'members-template.xlsx');
    }

    public function unitTemplate(Location $location): StreamedResponse
    {
        return $this->sheets->download(SpreadsheetService::UNIT_COLUMNS, [], 'units-template.xlsx');
    }

    public function exportMembers(Request $request): StreamedResponse
    {
        $data = $request->validate(['ids' => 'present|array', 'ids.*' => 'required|integer|distinct']);
        $ids = array_fill_keys($data['ids'], true);
        $rows = Member::with('user:id,email')->orderBy('last_name')->orderBy('first_name')->get()
            ->filter(fn (Member $member) => isset($ids[$member->id]))
            ->map(fn (Member $member) => [
                'email' => $member->user?->email, 'first_name' => $member->first_name,
                'last_name' => $member->last_name, 'phone_number' => $member->phone_number, 'category' => $member->category,
            ]);

        return $this->sheets->download(SpreadsheetService::MEMBER_COLUMNS, $rows, 'members.xlsx');
    }

    public function exportUnits(Location $location): StreamedResponse
    {
        return $this->sheets->download(SpreadsheetService::UNIT_COLUMNS, $location->units()->orderBy('code')->get(), 'units.xlsx');
    }

    public function previewMembers(Request $request): JsonResponse
    {
        return $this->preview($request, 'members', SpreadsheetService::MEMBER_COLUMNS);
    }

    public function importMembers(Request $request): JsonResponse
    {
        return $this->import($request, 'members', SpreadsheetService::MEMBER_COLUMNS);
    }

    public function previewUnits(Request $request, Location $location): JsonResponse
    {
        return $this->preview($request, 'units', SpreadsheetService::UNIT_COLUMNS, $location);
    }

    public function importUnits(Request $request, Location $location): JsonResponse
    {
        return $this->import($request, 'units', SpreadsheetService::UNIT_COLUMNS, $location);
    }

    private function preview(Request $request, string $kind, array $columns, ?Location $location = null): JsonResponse
    {
        $request->validate(['file' => 'required|file|max:5120']);
        $rows = $this->sheets->read($request->file('file'), $columns);

        return response()->json($this->imports->preview($kind, $rows, $request->user(), $location));
    }

    private function import(Request $request, string $kind, array $columns, ?Location $location = null): JsonResponse
    {
        $data = $request->validate(['file' => 'required|file|max:5120', 'signature' => 'required|string|size:64']);
        $rows = $this->sheets->read($request->file('file'), $columns);

        return response()->json($this->imports->apply($kind, $rows, $data['signature'], $request->user(), $location));
    }
}
