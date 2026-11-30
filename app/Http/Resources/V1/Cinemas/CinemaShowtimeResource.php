<?php

namespace App\Http\Resources\V1\Cinemas;

use App\Models\CinemaShowtime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CinemaShowtime */
class CinemaShowtimeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            /** The cinema's wall clock, without an offset (« 2026-11-30T20:30:00 »). */
            'starts_at' => $this->starts_at->format('Y-m-d\TH:i:s'),
            /** « 20:30 ». */
            'time' => $this->starts_at->format('H:i'),
            /** VF, VO, VOST, VFST (French, French subtitles), DUB (dubbed) or UNKNOWN. */
            'version' => (string) $this->version,
            /** ISO 639-1 language of the sound, when known. */
            'audio_language' => $this->audio_language === null ? null : (string) $this->audio_language,
            /** ISO 639-1 language of the subtitles, when there are some. */
            'subtitle_language' => $this->subtitle_language === null ? null : (string) $this->subtitle_language,
            /** 2D, 3D, IMAX, 4DX, DOLBY, SCREENX, RPX, XD, PLF or UNKNOWN. */
            'format' => (string) $this->format,
            'is_3d' => (bool) $this->is_3d,
            'room' => $this->room === null ? null : (string) $this->room,
            /** The cinema's booking page for this showtime. */
            'booking_url' => $this->booking_url === null ? null : (string) $this->booking_url,
        ];
    }
}
