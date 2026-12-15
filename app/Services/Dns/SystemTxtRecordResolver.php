<?php

namespace App\Services\Dns;

/**
 * The real resolver: PHP's own `dns_get_record`, with every failure flattened to "no record".
 *
 * `dns_get_record()` EMITS A WARNING AND RETURNS `false` for a name that does not resolve, and a
 * warning here would land in whatever the application's error handler does with one -- on a
 * settings save that is noise at best and a converted exception at worst. `@` plus the `false`
 * check is deliberate and is the narrowest place to put it: one call, one suppression.
 *
 * TXT STRINGS ARE CHUNKED BY THE PROTOCOL. A TXT record longer than 255 bytes is published as
 * several strings which a resolver returns as `entries`, and PHP exposes BOTH: `txt` holds the
 * first string only, `entries` holds them all. A challenge token is short, but a merchant's zone
 * may well carry the token appended to an existing long record, so both shapes are read and
 * `entries` is joined the way the protocol says to -- concatenated with no separator.
 */
final class SystemTxtRecordResolver implements TxtRecordResolver
{
    /** @return list<string> */
    public function txt(string $name): array
    {
        if ($name === '') {
            return [];
        }

        $records = @dns_get_record($name, DNS_TXT);

        if (! is_array($records)) {
            return [];
        }

        $values = [];

        foreach ($records as $record) {
            if (isset($record['entries']) && is_array($record['entries'])) {
                $values[] = implode('', array_map('strval', $record['entries']));
            }

            if (isset($record['txt']) && is_string($record['txt'])) {
                $values[] = $record['txt'];
            }
        }

        return array_values(array_unique(array_filter($values, static fn ($v): bool => $v !== '')));
    }
}
