<?php

use App\Models\Booking;
use App\Models\Therapist;
use App\Models\TherapistAvailability;
use App\Models\TherapistLeaveRequest;
use App\Support\ClinicTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function leaveTherapist(string $name, string $email): Therapist
{
    $therapist = Therapist::create(['full_name' => $name, 'email' => $email, 'password' => Hash::make('x-uji-pass'), 'status' => 'active']);

    foreach (range(1, 7) as $day) {
        TherapistAvailability::create(['therapist_id' => $therapist->id, 'day_of_week' => $day, 'start_time' => '09:00', 'end_time' => '10:00', 'slot_duration_minutes' => 60, 'capacity' => 1, 'status' => 'active']);
    }

    return $therapist;
}

function leaveFor(Therapist $therapist, string $start, string $end, string $status): TherapistLeaveRequest
{
    return TherapistLeaveRequest::create(['therapist_id' => $therapist->id, 'start_date' => $start, 'end_date' => $end, 'status' => $status]);
}

function slotCapacityOn($test, string $date): int
{
    $slots = $test->get('/booking?date='.$date)->viewData('timeSlots');

    return (int) (collect($slots)->firstWhere('time', '09:00')['capacity'] ?? 0);
}

it('cuti approved mengurangi kapasitas slot hanya pada tanggal cuti dan hanya untuk terapis tsb', function () {
    $a = leaveTherapist('Fisio A', 'a@uji.test');
    leaveTherapist('Fisio B', 'b@uji.test');

    $date = ClinicTime::now()->addDays(3)->toDateString();
    $outside = ClinicTime::now()->addDays(10)->toDateString();

    expect(slotCapacityOn($this, $date))->toBe(2);

    leaveFor($a, $date, $date, 'approved');

    expect(slotCapacityOn($this, $date))->toBe(1)
        ->and(slotCapacityOn($this, $outside))->toBe(2);
});

it('cuti pending atau rejected tidak memblokir slot', function () {
    $a = leaveTherapist('Fisio A', 'a@uji.test');
    $date = ClinicTime::now()->addDays(3)->toDateString();

    leaveFor($a, $date, $date, 'pending');
    leaveFor($a, $date, $date, 'rejected');

    expect(slotCapacityOn($this, $date))->toBe(1);
});

it('booking publik ditolak saat satu-satunya terapis sedang cuti approved, dan diterima di luar tanggal cuti', function () {
    $a = leaveTherapist('Fisio A', 'a@uji.test');
    $leaveDate = ClinicTime::now()->addDays(3)->toDateString();
    $otherDate = ClinicTime::now()->addDays(4)->toDateString();
    leaveFor($a, $leaveDate, ClinicTime::now()->addDays(3)->toDateString(), 'approved');

    $payload = fn (string $date) => ['full_name' => 'Calon Pasien', 'whatsapp' => '081299990001', 'service' => 'Konsultasi', 'booking_date' => $date, 'booking_time' => '09:00'];

    $this->post('/booking', $payload($leaveDate))->assertSessionHasErrors('booking_time');
    expect(Booking::count())->toBe(0);

    $this->post('/booking', $payload($otherDate))->assertSessionHasNoErrors();
    expect(Booking::count())->toBe(1);
});

it('owner memutuskan cuti: tercatat siapa dan kapan, lalu keputusan terkunci', function () {
    $a = leaveTherapist('Fisio A', 'a@uji.test');
    $leave = leaveFor($a, '2027-01-10', '2027-01-12', 'pending');

    $this->withSession(ownerSession(['admin_email' => 'owner@uji.test']))
        ->post("/owner/staff-leaves/{$leave->id}/review", ['status' => 'approved', 'admin_note' => 'Oke'])
        ->assertRedirect('/owner/staff-leaves')->assertSessionHas('success');

    $leave->refresh();
    expect($leave->status)->toBe('approved')
        ->and($leave->reviewed_by)->toBe('owner@uji.test')
        ->and($leave->reviewed_at)->not->toBeNull();

    $this->withSession(ownerSession(['admin_email' => 'owner@uji.test']))
        ->post("/owner/staff-leaves/{$leave->id}/review", ['status' => 'rejected', 'admin_note' => 'Berubah pikiran'])
        ->assertRedirect('/owner/staff-leaves')->assertSessionHas('error');

    $leave->refresh();
    expect($leave->status)->toBe('approved')->and($leave->admin_note)->toBe('Oke');
});

it('Pending Leave di Owner Dashboard menghitung semua cuti pending, bukan hanya 8 terbaru', function () {
    $a = leaveTherapist('Fisio A', 'a@uji.test');

    foreach (range(1, 10) as $i) {
        leaveFor($a, '2027-02-0'.min($i, 9), '2027-02-0'.min($i, 9), 'pending');
    }

    foreach (range(1, 3) as $i) {
        leaveFor($a, '2027-03-0'.$i, '2027-03-0'.$i, 'approved');
    }

    $this->withSession(ownerSession())->get('/owner/dashboard')
        ->assertOk()
        ->assertViewHas('summary', fn ($summary) => $summary['pending_leave'] === 10);
});
