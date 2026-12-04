<?php

namespace Tests\Unit;

use App\Security\Envelope;
use App\Security\EnvelopeExpired;
use App\Security\EnvelopeInvalid;
use App\Security\KeyRing;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Week 14: AES-256-GCM envelope and key ring, without Laravel or a database. */
class EnvelopeTest extends TestCase
{
    private string $key;

    private DateTimeImmutable $now;

    private const PAYLOAD = ['idempotencyKey' => 'summary:2026-10-25:v1', 'businessDate' => '2026-10-25', 'totals' => ['total' => 3]];

    protected function setUp(): void
    {
        $this->key = random_bytes(32);
        $this->now = new DateTimeImmutable('2026-10-26T09:00:00Z');
    }

    private function seal(?string $key = null, string $kid = 'k1', array $payload = self::PAYLOAD): array
    {
        return Envelope::seal($payload, $kid, $key ?? $this->key, $this->now, 300);
    }

    private function ring(): KeyRing
    {
        return new KeyRing(['k1' => $this->key]);
    }

    public function test_round_trip_returns_the_same_payload(): void
    {
        $opened = Envelope::open($this->seal(), $this->ring(), $this->now);
        $this->assertSame(self::PAYLOAD, $opened->payload);
        $this->assertSame('k1', $opened->keyId);
    }

    public function test_s31_one_changed_ciphertext_byte_is_invalid(): void
    {
        $e = $this->seal();
        $c = base64_decode($e['c']);
        $c[0] = chr(ord($c[0]) ^ 1);
        $e['c'] = base64_encode($c);
        $this->expectException(EnvelopeInvalid::class);
        Envelope::open($e, $this->ring(), $this->now);
    }

    public function test_s32_a_changed_header_is_invalid(): void
    {
        $e = $this->seal();
        $e['exp'] = '2030-01-01T00:00:00.000Z';
        $this->expectException(EnvelopeInvalid::class);
        Envelope::open($e, $this->ring(), $this->now);
    }

    public function test_s33_wrong_key_and_unknown_key_id_look_the_same(): void
    {
        foreach ([$this->seal(random_bytes(32)), $this->seal(null, 'k9')] as $e) {
            try {
                Envelope::open($e, $this->ring(), $this->now);
                $this->fail('accepted');
            } catch (EnvelopeInvalid) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_s35_an_expired_genuine_envelope_is_expired_not_invalid(): void
    {
        $e = $this->seal();
        $this->expectException(EnvelopeExpired::class);
        Envelope::open($e, $this->ring(), $this->now->modify('+300 seconds'));
    }

    public function test_s40_bad_keys_are_refused_without_printing_them(): void
    {
        $short = base64_encode(str_repeat('x', 16));
        foreach ([null, '', "k1:{$short}", 'k1:not*base64', 'nocolon'] as $spec) {
            try {
                KeyRing::parse($spec);
                $this->fail('accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertStringNotContainsString($short, $e->getMessage());
            }
        }
    }

    public function test_s41_rotation_old_key_works_until_removed(): void
    {
        $next = random_bytes(32);
        $both = new KeyRing(['k1' => $this->key, 'k2' => $next]);
        Envelope::open($this->seal(), $both, $this->now);
        Envelope::open($this->seal($next, 'k2'), $both, $this->now);
        $this->expectException(EnvelopeInvalid::class);
        Envelope::open($this->seal(), new KeyRing(['k2' => $next]), $this->now);
    }

    public function test_s43_the_envelope_has_no_readable_content(): void
    {
        $wire = json_encode($this->seal(null, 'k1', self::PAYLOAD + ['marker' => 'READABLE-MARKER-TEXT']));
        $this->assertStringNotContainsString('READABLE-MARKER-TEXT', $wire);
        $this->assertStringNotContainsString('businessDate', $wire);
        $this->assertStringNotContainsString('totals', $wire);
    }

    public function test_nonces_and_message_ids_are_not_repeated(): void
    {
        $nonces = $ids = [];
        for ($i = 0; $i < 300; $i++) {
            $e = $this->seal();
            $nonces[$e['n']] = true;
            $ids[$e['mid']] = true;
        }
        $this->assertCount(300, $nonces);
        $this->assertCount(300, $ids);
    }
}
