<?php

namespace App\Modules\Monitoring\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Monitoring\Services\ShareLinkService;
use Illuminate\Http\Request;

/** Tampilan publik Control Tower lewat tautan berbagi — tanpa login, dijaga token + PIN + sesi tunggal. */
class PublicShareController extends Controller
{
    public function __construct(private readonly ShareLinkService $shares) {}

    /** POST /public/share/{token}/unlock {pin} */
    public function unlock(Request $request, string $token)
    {
        $d = $request->validate(['pin' => ['required', 'digits:6']]);
        $link = $this->shares->find($token);
        abort_if($link === null, 404, 'Tautan tidak ditemukan.');

        $r = $this->shares->unlock($link, $d['pin'], $request);
        if (! $r['ok']) {
            return response()->json(['code' => $r['error'], 'message' => match ($r['error']) {
                'expired' => 'Tautan sudah kedaluwarsa atau dicabut.',
                'locked' => 'Terlalu banyak PIN salah. Coba lagi 15 menit lagi.',
                'busy' => 'Tautan sedang dipakai di perangkat lain.',
                default => 'PIN salah.',
            }], $r['status']);
        }

        return response()->json(['data' => ['session' => $r['session'], 'label' => $link->label]]);
    }

    /** GET /public/share/{token}/data — header X-Share-Session. */
    public function data(Request $request, string $token)
    {
        $link = $this->shares->find($token);
        abort_if($link === null, 404, 'Tautan tidak ditemukan.');
        abort_if(! $link->isActive(), 410, 'Tautan sudah kedaluwarsa atau dicabut.');
        abort_if(! $this->shares->validSession($link, $request->header('X-Share-Session')), 401, 'Sesi tidak berlaku.');

        return response()->json(['data' => $this->shares->data($link)]);
    }

    /** GET /public/share/{token}/camera?plate — kamera JALAN saja, hanya bila tautan mengizinkan. */
    public function camera(Request $request, string $token)
    {
        $d = $request->validate(['plate' => ['required', 'string', 'max:20']]);
        $link = $this->shares->find($token);
        abort_if($link === null, 404, 'Tautan tidak ditemukan.');
        abort_if(! $link->isActive(), 410, 'Tautan sudah kedaluwarsa atau dicabut.');
        abort_if(! $this->shares->validSession($link, $request->header('X-Share-Session')), 401, 'Sesi tidak berlaku.');

        return response()->json(['data' => $this->shares->camera($link, trim($d['plate']), $request)]);
    }
}
