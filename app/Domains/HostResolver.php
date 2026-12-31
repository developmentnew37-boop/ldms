<?php

namespace App\Domains;

interface HostResolver
{
    /**
     * @return list<string>
     */
    public function addresses(string $host): array;
}
