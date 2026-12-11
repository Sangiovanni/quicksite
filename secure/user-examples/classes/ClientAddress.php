<?php
/**
 * How a limit per address counts an address.
 */

declare(strict_types=1);

namespace QuickSite\UserExamples;

/**
 * Turns the address the engine hands over into what a limit per address counts, the sign-in's and the registration's alike.
 *
 * A whole IPv4 address; the first 64 bits of an IPv6 one, written
 * `<prefix>::/64`, since one IPv6 machine is usually handed a whole /64 and
 * can draw a fresh address from it for every attempt; an IPv4 address written
 * as IPv6 (`::ffff:a.b.c.d`, how a dual-stack server may report one) as that
 * IPv4 address, its first 64 bits being the same for every IPv4 visitor.
 * Anything that is no address is kept as it is.
 *
 * The address is the connection's own, as the web server gives it: behind a
 * reverse proxy the server restores the visitor's address from the proxy it
 * trusts (nginx's real_ip, Apache's mod_remoteip) before PHP sees it, or
 * every visitor shares the proxy's.
 */
final class ClientAddress
{
    /**
     * Returns what is counted of an address.
     */
    public static function counted(string $address): string
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return $address;
        }
        if (strlen($packed) === 16) {
            if (strncmp($packed, str_repeat("\0", 10) . "\xff\xff", 12) === 0) {
                return (string) inet_ntop(substr($packed, 12));
            }
            return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return (string) inet_ntop($packed);
    }

    /**
     * Returns the key a store keeps an address under: the SHA-256 of what is counted of it, so that no address sits in a file in clear.
     */
    public static function key(string $address): string
    {
        return hash('sha256', self::counted($address));
    }
}
