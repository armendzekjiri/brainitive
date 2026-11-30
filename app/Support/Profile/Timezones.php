<?php

namespace App\Support\Profile;

use DateTimeZone;
use Illuminate\Http\Request;

/**
 * Browsers (Chrome's ICU) still report old time zone names such as "Asia/Calcutta". Whether PHP
 * knows them depends on the system's tzdata: Debian/Ubuntu moved the old links to the optional
 * `tzdata-legacy` package, so `timezone:all_with_bc` rejects them there. We store the current
 * name instead, so a zone works everywhere.
 */
final class Timezones
{
    /** Old name → current name (tzdata's `backward` file, the ones browsers still send). */
    private const LEGACY = [
        'Africa/Asmera' => 'Africa/Asmara',
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires',
        'America/Catamarca' => 'America/Argentina/Catamarca',
        'America/Cordoba' => 'America/Argentina/Cordoba',
        'America/Godthab' => 'America/Nuuk',
        'America/Indianapolis' => 'America/Indiana/Indianapolis',
        'America/Jujuy' => 'America/Argentina/Jujuy',
        'America/Louisville' => 'America/Kentucky/Louisville',
        'America/Mendoza' => 'America/Argentina/Mendoza',
        'Asia/Ashkhabad' => 'Asia/Ashgabat',
        'Asia/Calcutta' => 'Asia/Kolkata',
        'Asia/Chongqing' => 'Asia/Shanghai',
        'Asia/Dacca' => 'Asia/Dhaka',
        'Asia/Kashgar' => 'Asia/Urumqi',
        'Asia/Katmandu' => 'Asia/Kathmandu',
        'Asia/Macao' => 'Asia/Macau',
        'Asia/Rangoon' => 'Asia/Yangon',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
        'Asia/Tel_Aviv' => 'Asia/Jerusalem',
        'Asia/Thimbu' => 'Asia/Thimphu',
        'Asia/Ujung_Pandang' => 'Asia/Makassar',
        'Asia/Ulan_Bator' => 'Asia/Ulaanbaatar',
        'Atlantic/Faeroe' => 'Atlantic/Faroe',
        'Europe/Kiev' => 'Europe/Kyiv',
        'Europe/Uzhgorod' => 'Europe/Kyiv',
        'Europe/Zaporozhye' => 'Europe/Kyiv',
        'Pacific/Enderbury' => 'Pacific/Kanton',
        'Pacific/Ponape' => 'Pacific/Pohnpei',
        'Pacific/Truk' => 'Pacific/Chuuk',
    ];

    /** The current name of an old one (when this system knows it); anything else unchanged. */
    public static function canonical(?string $zone): ?string
    {
        $current = $zone !== null ? (self::LEGACY[$zone] ?? null) : null;

        return $current !== null && in_array($current, DateTimeZone::listIdentifiers(), true) ? $current : $zone;
    }

    /** Swap an old `timezone` input for its current name before validation. */
    public static function normalizeInput(Request $request): void
    {
        $zone = $request->input('timezone');
        if (is_string($zone)) {
            $request->merge(['timezone' => self::canonical($zone)]);
        }
    }
}
