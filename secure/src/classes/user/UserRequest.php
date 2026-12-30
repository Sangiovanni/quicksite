<?php
/**
 * What the engine hands the user interface about the request it answers.
 */

declare(strict_types=1);

namespace QuickSite;

use InvalidArgumentException;

/**
 * What the engine hands the user interface about a request, read-only: its surface, whether it came over HTTPS, its headers, its cookies and the client's address.
 *
 * Built from plain values, and refused when one is misshapen: a surface
 * other than api or page, a header's name that is empty or not in lower
 * case, a header or a cookie that isn't a string. A name made of digits is
 * an integer key, as PHP holds it.
 */
final class UserRequest
{
    /** The surfaces a request comes from: api for a command and the panel's JSON endpoint, page for a panel page and a project's preview. */
    public const SURFACES = ['api', 'page'];

    /**
     * @param string $surface api for a command, page for a panel page
     * @param bool $https whether the request came over HTTPS
     * @param array<array-key, string> $headers the headers handed over, each by its name in lower case; for a page never authorization, whatever was sent
     * @param array<array-key, string> $cookies every cookie, by its name
     * @param string $ip the client's address, as the web server gives it
     * @throws InvalidArgumentException when a value is misshapen
     */
    public function __construct(
        public readonly string $surface,
        public readonly bool $https,
        #[\SensitiveParameter] public readonly array $headers,
        #[\SensitiveParameter] public readonly array $cookies,
        public readonly string $ip,
    ) {
        if (!in_array($surface, self::SURFACES, true)) {
            throw new InvalidArgumentException('a request\'s surface is api or page');
        }
        foreach ($headers as $name => $value) {
            if ((string) $name === '' || strtolower((string) $name) !== (string) $name || !is_string($value)) {
                throw new InvalidArgumentException('a request\'s headers are strings, each by its name in lower case');
            }
        }
        foreach ($cookies as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('a request\'s cookies are strings, each by its name');
            }
        }
    }

    /**
     * Returns the bearer the request sent when it begins as an agent's token does (UserAgentAccess::AGENT_TOKEN_MARK), whole or not, or null.
     *
     * What follows the scheme is taken whole: a space inside a token is a wrong
     * copy of it, and not another credential.
     */
    public function agentToken(): ?string
    {
        $sent = trim($this->headers['authorization'] ?? '');
        $bearer = preg_match('/^Bearer\s+/i', $sent, $scheme) === 1 ? substr($sent, strlen($scheme[0])) : '';
        return str_starts_with($bearer, UserAgentAccess::AGENT_TOKEN_MARK) ? $bearer : null;
    }
}
