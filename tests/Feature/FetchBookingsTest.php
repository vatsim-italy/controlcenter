<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FetchBookingsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_skips_unknown_members_and_positions_and_imports_the_rest(): void
    {
        $user = User::factory()->create();
        $position = Position::factory()->create();

        Http::fake(['atc-bookings.vatsim.net/*' => Http::response([
            $this->booking(1, 99999999, $position->callsign),
            $this->booking(2, $user->id, 'NOPE_TWR'),
            $this->booking(3, $user->id, $position->callsign),
        ])]);

        $this->artisan('bookings:fetch-vatsim')->assertSuccessful();

        $booking = Booking::sole();
        $this->assertSame($user->id, (int) $booking->user_id);
        $this->assertSame($position->id, (int) $booking->position_id);
        $this->assertTrue((bool) $booking->training);
    }

    #[Test]
    public function it_does_not_import_the_same_booking_twice(): void
    {
        $user = User::factory()->create();
        $position = Position::factory()->create();

        Http::fake(['atc-bookings.vatsim.net/*' => Http::response([
            $this->booking(1, $user->id, $position->callsign),
        ])]);

        $this->artisan('bookings:fetch-vatsim')->assertSuccessful();
        $this->artisan('bookings:fetch-vatsim')->assertSuccessful();

        $this->assertSame(1, Booking::count());
    }

    /**
     * @return array<string, int|string>
     */
    private function booking(int $id, int $cid, string $callsign): array
    {
        return [
            'id' => $id,
            'cid' => $cid,
            'callsign' => $callsign,
            'start' => '2027-01-10 18:00:00',
            'end' => '2027-01-10 20:00:00',
            'type' => 'training',
            'subdivision' => 'ITA',
        ];
    }
}
