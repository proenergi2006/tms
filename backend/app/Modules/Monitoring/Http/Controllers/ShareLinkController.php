<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Monitoring\Models\ShareLink;
use App\Modules\Monitoring\Services\ShareLinkService;
use Illuminate\Http\Request;

/** Kelola tautan berbagi Control Tower (permission monitoring.manage). */
class ShareLinkController extends Controller
{
    public function __construct(private readonly ShareLinkService $shares) {}

    private function row(ShareLink $l): array
    {
        return [
            'id' => $l->id, 'label' => $l->label, 'allow_camera' => $l->allow_camera, 'branch_id' => $l->branch_id, 'branch' => $l->branch?->name,
            'status' => $l->status(), 'expires_at' => $l->expires_at, 'revoked_at' => $l->revoked_at, 'open_count' => $l->open_count, 'last_opened_at' => $l->last_opened_at,
            'created_by' => $l->creator?->name, 'created_at' => $l->created_at,
        ];
    }

    public function index()
    {
        return response()->json(['data' => ShareLink::query()->with(['creator:id,name', 'branch:id,name'])->latest()->limit(100)->get()->map(fn ($l) => $this->row($l))->all()]);
    }

    /** POST — token dan PIN hanya dikembalikan di respons ini. */
    public function store(Request $request)
    {
        $d = $request->validate(['label' => ['required', 'string', 'max:100'], 'branch_id' => ['nullable', 'integer', 'exists:branches,id'], 'days' => ['required', 'integer', 'min:1', 'max:30'], 'camera' => ['sometimes', 'boolean']]);
        $camera = (bool) ($d['camera'] ?? false);
        // Tautan yang membuka kamera berlaku paling lama 1 hari.
        abort_if($camera && (int) $d['days'] > 1, 422, 'Tautan dengan kamera berlaku maksimal 1 hari.');
        $made = $this->shares->create($request->user(), $d['label'], $d['branch_id'] ?? null, (int) $d['days'], $camera);

        return response()->json(['data' => $this->row($made['link']->load(['creator:id,name', 'branch:id,name'])) + [
            'url' => rtrim((string) config('app.url'), '/').'/share/'.$made['token'], 'pin' => $made['pin'],
        ]], 201);
    }

    public function destroy(int $id)
    {
        $link = ShareLink::query()->findOrFail($id);
        $link->update(['revoked_at' => $link->revoked_at ?? now(), 'session_hash' => null]);

        return response()->json(['data' => $this->row($link->load(['creator:id,name', 'branch:id,name']))]);
    }

    public function logs(int $id)
    {
        $link = ShareLink::query()->findOrFail($id);

        return response()->json(['data' => $link->logs()->latest()->limit(50)->get(['action', 'ip', 'user_agent', 'created_at'])]);
    }
}
