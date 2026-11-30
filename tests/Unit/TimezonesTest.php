<?php

namespace Tests\Unit;

use App\Support\Profile\Timezones;
use PHPUnit\Framework\TestCase;

class TimezonesTest extends TestCase
{
    public function test_old_names_browsers_send_become_the_current_ones(): void
    {
        $this->assertSame('Asia/Kolkata', Timezones::canonical('Asia/Calcutta'));
        $this->assertSame('Asia/Ho_Chi_Minh', Timezones::canonical('Asia/Saigon'));
        $this->assertSame('America/Argentina/Buenos_Aires', Timezones::canonical('America/Buenos_Aires'));
    }

    public function test_current_unknown_and_empty_names_stay_as_they_are(): void
    {
        $this->assertSame('Europe/Berlin', Timezones::canonical('Europe/Berlin'));
        $this->assertSame('Mars/Olympus', Timezones::canonical('Mars/Olympus')); // validation rejects it
        $this->assertNull(Timezones::canonical(null));
    }
}
