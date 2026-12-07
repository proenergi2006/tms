<?php

namespace App\Http\Controllers;

use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $httpRequest)
    {
        $notifications = Notification::where('user_id', $httpRequest->user()->id)
            ->with('resolvedBy')
            ->when($httpRequest->filled('is_read'), fn ($q) => $q->where('is_read', $httpRequest->boolean('is_read')))
            ->latest()
            ->paginate($httpRequest->integer('per_page', 15));

        return NotificationResource::collection($notifications);
    }

    public function markRead(Request $httpRequest, Notification $notification)
    {
        abort_unless($notification->user_id === $httpRequest->user()->id, 403);

        $notification->update(['is_read' => true]);

        return new NotificationResource($notification);
    }

    public function markAllRead(Request $httpRequest)
    {
        Notification::where('user_id', $httpRequest->user()->id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->noContent();
    }

    /**
     * Menandai TINDAK LANJUT (bukan sekadar dibaca, lihat catatan di
     * migration add_resolved_to_notifications_table) — sebelumnya begitu
     * alert dibaca, tidak ada jejak apakah masalahnya sungguh ditangani atau
     * cuma diabaikan. Idempoten: memanggil ulang pada notifikasi yang sudah
     * resolved TIDAK menimpa resolved_at/resolved_by yang lama (siapa yang
     * PERTAMA menyelesaikan tetap tercatat), cuma resolution_note yang bisa
     * diperbarui.
     */
    public function resolve(Request $httpRequest, Notification $notification)
    {
        abort_unless($notification->user_id === $httpRequest->user()->id, 403);

        $httpRequest->validate(['note' => ['nullable', 'string', 'max:1000']]);

        $notification->update([
            'is_read' => true,
            'resolved_at' => $notification->resolved_at ?? now(),
            'resolved_by_user_id' => $notification->resolved_by_user_id ?? $httpRequest->user()->id,
            'resolution_note' => $httpRequest->input('note', $notification->resolution_note),
        ]);

        return new NotificationResource($notification->fresh('resolvedBy'));
    }
}
