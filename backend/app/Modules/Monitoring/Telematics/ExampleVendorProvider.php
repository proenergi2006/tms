<?php

namespace App\Modules\Monitoring\Telematics;

/**
 * CONTOH adapter untuk vendor dengan format sendiri — hanya template. Ganti
 * isi parseWebhook()/pull() sesuai dokumentasi vendor terpilih. Yang
 * dikerjakan di sini hanya menerjemahkan field; penilaian/alert/dashboard
 * tidak berubah.
 *
 * Format contoh (fiktif): {"events":[{"eventId":"E1","imei":"8601...","plateNo":"B 1234 XX",
 *   "type":"FATIGUE_L2","ts":1767500000,"gps":{"lat":-6.2,"lon":106.8},"speed":64,"clip":"https://..."}]}
 */
class ExampleVendorProvider extends CanonicalProvider
{
    public function parseWebhook(array $body): array
    {
        $items = [];
        foreach ($body['events'] ?? [] as $e) {
            $items[] = [
                'kind' => 'event',
                'id' => $e['eventId'],
                'device_id' => $e['imei'] ?? null,
                'plate' => $e['plateNo'] ?? null,
                'code' => $e['type'],
                'time' => date('c', (int) $e['ts']),
                'lat' => $e['gps']['lat'] ?? null,
                'lng' => $e['gps']['lon'] ?? null,
                'speed' => $e['speed'] ?? null,
                'video_url' => $e['clip'] ?? null,
            ];
        }

        return $items;
    }
}
