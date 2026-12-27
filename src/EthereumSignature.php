<?php declare(strict_types=1);

namespace TgApp;

use phpseclib4\Crypt\Hash;
use phpseclib4\Math\BigInteger;

/**
 * Verify Ethereum personal_sign signatures (the format MetaMask produces)
 * without an external web3 library. Only public data is used: the message,
 * the 65-byte signature and the claimed address.
 */
final class EthereumSignature
{
    private const P = 'fffffffffffffffffffffffffffffffffffffffffffffffffffffffefffffc2f';
    private const N = 'fffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364141';
    private const GX = '79be667ef9dcbbac55a06295ce870b07029bfcdb2dce28d959f2815b16f81798';
    private const GY = '483ada7726a3c4655da4fbfc0e1108a8fd17b448a68554199c47d08ffb10d4b8';

    private static ?BigInteger $p = null;
    private static ?BigInteger $n = null;
    private static ?BigInteger $gx = null;
    private static ?BigInteger $gy = null;

    /** Normalize an Ethereum address to lowercase 0x + 40 hex chars, or null. */
    public static function normalizeAddress(string $address): ?string
    {
        $address = strtolower(trim($address));
        return preg_match('/^0x[0-9a-f]{40}$/', $address) === 1 ? $address : null;
    }

    /** EIP-191 message hash input: "\x19Ethereum Signed Message:\n<len><message>". */
    public static function personalMessage(string $message): string
    {
        return "\x19Ethereum Signed Message:\n" . strlen($message) . $message;
    }

    public static function keccak(string $data): string
    {
        return (new Hash('keccak256'))->hash($data);
    }

    /** True when $signature is a valid personal_sign signature by $address of $message. */
    public static function verify(string $message, string $signature, string $address): bool
    {
        $expected = self::normalizeAddress($address);
        if ($expected === null) {
            return false;
        }
        $recovered = self::recoverAddress($message, $signature);
        return $recovered !== null && hash_equals($expected, $recovered);
    }

    /** Recover the lowercase signer address from a personal_sign signature. */
    public static function recoverAddress(string $message, string $signature): ?string
    {
        $sig = strtolower(trim($signature));
        if (str_starts_with($sig, '0x')) {
            $sig = substr($sig, 2);
        }
        if (preg_match('/^[0-9a-f]{130}$/', $sig) !== 1) {
            return null;
        }

        $one = new BigInteger(1);
        $zero = new BigInteger(0);
        $p = self::p();
        $n = self::n();
        $r = new BigInteger(substr($sig, 0, 64), 16);
        $s = new BigInteger(substr($sig, 64, 64), 16);
        $v = (int) hexdec(substr($sig, 128, 2));
        if ($v >= 27) {
            $v -= 27;
        }
        if ($v < 0 || $v > 3) {
            return null;
        }
        if ($r->compare($one) < 0 || $r->compare($n) >= 0) {
            return null;
        }
        if ($s->compare($one) < 0 || $s->compare($n) >= 0) {
            return null;
        }

        // Point R: x = r (+ n for the rare recid 2/3), y from the curve with
        // the parity given by recid.
        $x = $r;
        if ($v >= 2) {
            $x = $x->add($n);
        }
        if ($x->compare($p) >= 0) {
            return null;
        }
        $y2 = self::mod($x->multiply($x)->multiply($x)->add(new BigInteger(7)), $p);
        // secp256k1 prime p % 4 == 3, so sqrt(y2) = y2^((p+1)/4) mod p.
        $y = $y2->modPow($p->add($one)->bitwise_rightShift(2), $p);
        if (self::mod($y->multiply($y), $p)->compare($y2) !== 0) {
            return null;
        }
        if ($y->isOdd() !== (($v & 1) === 1)) {
            $y = $p->subtract($y);
        }
        $pointR = [$x, $y];

        $z = new BigInteger(bin2hex(self::keccak(self::personalMessage($message))), 16);
        $rInv = $r->modInverse($n);
        if ($rInv === null) {
            return null;
        }
        // Q = r^-1 * (s * R - z * G)
        $u1 = self::mod($n->subtract(self::mod($z, $n))->multiply($rInv), $n);
        $u2 = self::mod($s->multiply($rInv), $n);
        $q = self::pointAdd(self::pointMul([self::gx(), self::gy()], $u1), self::pointMul($pointR, $u2));
        if ($q === null) {
            return null;
        }

        $pub = str_pad($q[0]->toHex(), 64, '0', STR_PAD_LEFT) . str_pad($q[1]->toHex(), 64, '0', STR_PAD_LEFT);
        $hash = bin2hex(self::keccak((string) hex2bin($pub)));
        return '0x' . substr($hash, 24);
    }

    private static function p(): BigInteger
    {
        return self::$p ??= new BigInteger(self::P, 16);
    }

    private static function n(): BigInteger
    {
        return self::$n ??= new BigInteger(self::N, 16);
    }

    private static function gx(): BigInteger
    {
        return self::$gx ??= new BigInteger(self::GX, 16);
    }

    private static function gy(): BigInteger
    {
        return self::$gy ??= new BigInteger(self::GY, 16);
    }

    private static function mod(BigInteger $a, BigInteger $m): BigInteger
    {
        $r = $a->divide($m)[1];
        if ($r->isNegative()) {
            $r = $r->add($m);
        }
        return $r;
    }

    /** @param array{0:BigInteger,1:BigInteger}|null $a @param array{0:BigInteger,1:BigInteger}|null $b */
    private static function pointAdd(?array $a, ?array $b): ?array
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }
        $p = self::p();
        $zero = new BigInteger(0);
        [$x1, $y1] = $a;
        [$x2, $y2] = $b;
        if ($x1->compare($x2) === 0) {
            if (!self::mod($y1->add($y2), $p)->equals($zero)) {
                return null;
            }
            return self::pointDouble($a);
        }
        $dx = self::mod($x2->subtract($x1), $p);
        $inv = $dx->modInverse($p);
        if ($inv === null) {
            return null;
        }
        $m = self::mod(self::mod($y2->subtract($y1), $p)->multiply($inv), $p);
        $x3 = self::mod($m->multiply($m)->subtract($x1)->subtract($x2), $p);
        $y3 = self::mod($m->multiply($x1->subtract($x3))->subtract($y1), $p);
        return [$x3, $y3];
    }

    /** @param array{0:BigInteger,1:BigInteger} $a */
    private static function pointDouble(array $a): ?array
    {
        [$x, $y] = $a;
        $p = self::p();
        if ($y->equals(new BigInteger(0))) {
            return null;
        }
        $den = self::mod($y->multiply(new BigInteger(2)), $p);
        $inv = $den->modInverse($p);
        if ($inv === null) {
            return null;
        }
        $m = self::mod(self::mod($x->multiply($x)->multiply(new BigInteger(3)), $p)->multiply($inv), $p);
        $x3 = self::mod($m->multiply($m)->subtract($x->multiply(new BigInteger(2))), $p);
        $y3 = self::mod($m->multiply($x->subtract($x3))->subtract($y), $p);
        return [$x3, $y3];
    }

    /** @param array{0:BigInteger,1:BigInteger}|null $point */
    private static function pointMul(?array $point, BigInteger $k): ?array
    {
        $result = null;
        $addend = $point;
        $bits = $k->toBits();
        for ($i = strlen($bits) - 1; $i >= 0; $i--) {
            if ($bits[$i] === '1') {
                $result = self::pointAdd($result, $addend);
            }
            $addend = self::pointDouble($addend);
        }
        return $result;
    }
}
