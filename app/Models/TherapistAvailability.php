<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TherapistAvailability extends Model
{
    protected $fillable = [
        'therapist_id',
        'valid_from',
        'valid_until',
        'day_of_week',
        'start_time',
        'end_time',
        'slot_duration_minutes',
        'capacity',
        'status',
        'notes',
    ];

    protected $casts = [
        'valid_from' => 'date',
        'valid_until' => 'date',
        'day_of_week' => 'integer',
        'slot_duration_minutes' => 'integer',
        'capacity' => 'integer',
    ];

    /**
     * Aturan jadwal aktif yang berlaku pada tanggal tertentu (hari, periode berlaku), tanpa terapis
     * yang punya cuti berstatus approved yang mencakup tanggal itu. Satu-satunya sumber kapasitas slot booking.
     */
    public function scopeBookableOn(Builder $query, string $date): Builder
    {
        $dayOfWeek = (int) Carbon::parse($date)->isoWeekday();

        return $query->where('status', 'active')
            ->where('day_of_week', $dayOfWeek)
            ->where(function ($q) use ($date) {
                $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', $date);
            })
            ->where(function ($q) use ($date) {
                $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $date);
            })
            ->whereNotIn('therapist_id', TherapistLeaveRequest::query()
                ->select('therapist_id')
                ->where('status', 'approved')
                ->whereDate('start_date', '<=', $date)
                ->whereDate('end_date', '>=', $date));
    }

    public function therapist()
    {
        return $this->belongsTo(Therapist::class);
    }

    public function getDayNameAttribute(): string
    {
        return match ((int) $this->day_of_week) {
            1 => 'Monday',
            2 => 'Tuesday',
            3 => 'Wednesday',
            4 => 'Thursday',
            5 => 'Friday',
            6 => 'Saturday',
            7 => 'Sunday',
            default => '-',
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return $this->status === 'active' ? 'Active' : 'Inactive';
    }
}
