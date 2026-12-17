<?php

namespace App\Jobs;

use App\Models\JurnalPhotoScan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class ProcessJurnalPhotoScan implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 170;

    public function __construct(public readonly int $scanId) {}

    public function handle(): void
    {
        $scan = JurnalPhotoScan::findOrFail($this->scanId);
        $scan->update(['status' => 'processing']);

        $attempts = [];

        try {
            $imageData = Storage::disk('local')->get($scan->image_path);
            $base64    = base64_encode($imageData);
            $mimeType  = $this->detectMime($scan->image_path);

            $prompt = <<<'PROMPT'
Ini adalah foto jurnal harian siswa Study Center NIAS yang sudah diisi manual dengan pulpen.
Template jurnal memiliki kolom: Hari/Tanggal | PL | PB | Ayat | Baca Alkitab | Hafal Ayat | Berdoa Pagi | Kelas SC | Pem. Minggu | Pem. Sabtu | Sapa Ortu/Guru | Rapikan Kasur.

Tugas kamu: baca foto ini dan ekstrak data yang terisi.

Kembalikan HANYA JSON berikut (tidak ada teks lain di luar JSON):
{
  "nama_siswa": "nama lengkap siswa dari header template",
  "cabang": "nama cabang dari header template",
  "minggu_label": "contoh: Minggu 32 (3 Agt - 9 Agt 2026)",
  "hari": {
    "YYYY-MM-DD": {
      "pl": true,
      "pb": false,
      "ayat": true,
      "Baca Alkitab": true,
      "Hafal Ayat": false,
      "Berdoa Pagi": true,
      "Kelas SC": false,
      "Pem. Minggu": false,
      "Pem. Sabtu": true,
      "Sapa Ortu/Guru": true,
      "Rapikan Kasur": false
    }
  }
}

Aturan:
- Gunakan format tanggal YYYY-MM-DD untuk key di "hari"
- Sel dengan tanda centang, contreng, atau coretan apapun = true
- Sel kosong atau tidak terisi = false
- Jika tanggal di foto tidak ada tahunnya, cari dari konteks minggu yang tertulis
- Hanya kembalikan JSON, tidak ada penjelasan lain
PROMPT;

            $baseUrl = rtrim((string) config('services.jurnal_scan.base_url'), '/');
            $apiKey  = (string) config('services.jurnal_scan.api_key');
            $models  = (array) config('services.jurnal_scan.models', []);
            $timeout = (int) config('services.jurnal_scan.timeout', 55);

            if ($baseUrl === '' || empty($models)) {
                throw new \RuntimeException('Konfigurasi layanan scan jurnal belum lengkap');
            }

            $parsed = null;
            $usedModel = null;
            $lastError = null;

            // Coba model gratis satu per satu; otomatis pindah model saat gagal/kuota habis.
            foreach ($models as $model) {
                try {
                    $text = $this->requestModel(
                        $baseUrl,
                        $apiKey,
                        $model,
                        $mimeType,
                        $base64,
                        $prompt,
                        $timeout
                    );

                    $candidate = $this->decodeJson($text);
                    if (! is_array($candidate) || ! isset($candidate['hari']) || ! is_array($candidate['hari']) || empty($candidate['hari'])) {
                        throw new \RuntimeException('JSON tidak valid atau data hari kosong');
                    }

                    $parsed = $candidate;
                    $usedModel = $model;
                    break;
                } catch (\Throwable $modelError) {
                    $lastError = $modelError->getMessage();
                    $attempts[] = $model . ': ' . $lastError;
                    Log::warning('ProcessJurnalPhotoScan model gagal, mencoba model berikutnya', [
                        'scan_id' => $this->scanId,
                        'model'   => $model,
                        'error'   => $lastError,
                    ]);
                }
            }

            if ($parsed === null) {
                throw new \RuntimeException('Semua model gratis gagal: ' . implode(' | ', $attempts));
            }

            $scan->update([
                'status'      => 'done',
                'result_json' => $parsed,
                'error_message' => null,
            ]);

            Log::info('ProcessJurnalPhotoScan selesai', [
                'scan_id' => $this->scanId,
                'model'   => $usedModel,
            ]);
        } catch (\Throwable $e) {
            Log::error('ProcessJurnalPhotoScan gagal', [
                'scan_id' => $this->scanId,
                'error'   => $e->getMessage(),
                'attempts' => $attempts,
            ]);
            $scan->update([
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ]);
        }
    }

    private function requestModel(
        string $baseUrl,
        string $apiKey,
        string $model,
        string $mimeType,
        string $base64,
        string $prompt,
        int $timeout
    ): string {
        $request = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout($timeout);

        $response = $request->post($baseUrl . '/chat/completions', [
            'model'      => $model,
            'max_tokens' => 4096,
            'temperature' => 0,
            'thinking'   => ['type' => 'disabled'],
            'messages'   => [[
                'role'    => 'user',
                'content' => [
                    [
                        'type'      => 'image_url',
                        'image_url' => [
                            'url' => 'data:' . $mimeType . ';base64,' . $base64,
                        ],
                    ],
                    ['type' => 'text', 'text' => $prompt],
                ],
            ]],
        ]);

        if (! $response->successful()) {
            $status = $response->status();
            $body = mb_substr(trim($response->body()), 0, 300);
            throw new \RuntimeException("HTTP {$status}: {$body}");
        }

        $raw = $response->body();
        $json = json_decode($raw, true);

        if (! is_array($json)) {
            // Sebagian provider mengembalikan SSE walau tanpa stream=true.
            $content = '';
            foreach (preg_split('/\r?\n/', $raw) as $line) {
                $line = trim($line);
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }
                $payload = trim(substr($line, 5));
                if ($payload === '' || $payload === '[DONE]') {
                    continue;
                }
                $chunk = json_decode($payload, true);
                if (! is_array($chunk)) {
                    continue;
                }
                foreach ($chunk['choices'] ?? [] as $choice) {
                    $delta = $choice['delta'] ?? $choice['message'] ?? [];
                    if (! empty($delta['content'])) {
                        $content .= $delta['content'];
                    }
                }
            }
            if ($content === '') {
                throw new \RuntimeException('Respons bukan JSON/SSE yang valid: ' . mb_substr($raw, 0, 200));
            }
            return $content;
        }

        $message = $json['choices'][0]['message'] ?? [];
        $content = $message['content'] ?? '';

        if (is_array($content)) {
            $content = collect($content)->map(fn ($part) => is_array($part) ? ($part['text'] ?? '') : (string) $part)->implode('');
        }

        if (trim((string) $content) === '') {
            $finish = $json['choices'][0]['finish_reason'] ?? 'unknown';
            throw new \RuntimeException("Konten kosong (finish_reason={$finish})");
        }

        return (string) $content;
    }

    private function decodeJson(string $text): ?array
    {
        $text = trim($text);
        // Buang pagar kode markdown bila ada.
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
        $text = preg_replace('/\s*```$/', '', $text);

        $candidate = json_decode($text, true);
        if (is_array($candidate)) {
            return $candidate;
        }

        $jsonStr = $this->extractJson($text);
        $candidate = json_decode($jsonStr, true);
        return is_array($candidate) ? $candidate : null;
    }

    private function detectMime(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }

    private function extractJson(string $text): string
    {
        if (preg_match('/\{.*\}/s', $text, $m)) {
            return $m[0];
        }
        return $text;
    }
}
