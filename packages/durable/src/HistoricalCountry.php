<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;

/** @internal Validate the effective fact without replacing the input. */
final class HistoricalCountry
{
    // Same assigned ISO 3166-1 alpha-2 data as the accepted JS durable implementation.
    // https://github.com/datasets/country-list/blob/ca393dfa16db21ce07be77902c1c129d63c86d9f/data.csv
    private const ASSIGNED = ' AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM'
        . ' BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX'
        . ' CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG'
        . ' GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR'
        . ' IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV'
        . ' LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE'
        . ' NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO'
        . ' RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF'
        . ' TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF'
        . ' WS YE YT ZA ZM ZW ';

    public static function isPresent(#[SensitiveParameter] mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        $country = preg_replace('/\A\p{White_Space}+|\p{White_Space}+\z/u', '', $value);
        if ($country === '') {
            return false;
        }
        // Go's simple uppercase maps dotless i and long s to ASCII as well.
        $country = strtoupper(strtr($country ?? '', ['ı' => 'I', 'ſ' => 'S']));
        if (!preg_match('/\A[A-Z]{2}\z/D', $country) || !str_contains(self::ASSIGNED, ' ' . $country . ' ')) {
            throw new DurableException('invalid_intent');
        }
        return true;
    }
}
