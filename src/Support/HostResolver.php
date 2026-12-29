<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

interface HostResolver
{
    /**
     * Every IPv4 and IPv6 address of a host, or an empty array when it has none.
     *
     * @return array<int, string>
     */
    public function resolve(string $host): array;
}
