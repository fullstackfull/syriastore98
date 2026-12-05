<?php
namespace Tests\Unit\Security;
use Tests\Support\Security\UnescapedOutputCensus as Census;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;
class ZzzMendelMergeCensusProbeTest extends TestCase {
    use StripsSourceComments;
    public function test_probe(): void {
        $root = dirname(__DIR__, 3);
        $reader = fn (string $p): string => $this->sourceWithoutComments($p);
        $sites = Census::sites($root, $reader);
        $unsafe = Census::unsafeByShape($root, $reader);
        $byForm = 0;
        foreach ($sites as $s) { if (preg_match('~^(?:\\\\)?(?:Form|Html)::~', $s['expr']) === 1) { $byForm++; } }
        fwrite(STDERR, sprintf("\nMERGED-CENSUS blade=%d scannable=%d sites=%d unsafe=%d safe=%d form=%d\n",
            count(Census::bladeFiles($root)), count(Census::scannableFiles($root)), count($sites),
            count($unsafe), count($sites) - count($unsafe), $byForm));
        $this->assertTrue(true);
    }
}
