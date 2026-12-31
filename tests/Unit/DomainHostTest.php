<?php

namespace Tests\Unit;

use App\Support\DomainHost;
use PHPUnit\Framework\TestCase;

class DomainHostTest extends TestCase
{
    public function test_public_hostname_is_normalized_and_builds_the_status_url(): void
    {
        $this->assertSame('aangankrafts.shop', DomainHost::normalize('  HTTPS://AanganKrafts.shop/api/status?x=1  '));
        $this->assertSame('https://aangankrafts.shop/api/status', DomainHost::statusUrl('aangankrafts.shop'));
        $this->assertSame('https://aangankrafts.shop/api/hidden-links/toggle-visibility', DomainHost::hiddenLinksToggleVisibilityUrl('aangankrafts.shop'));
    }

    public function test_private_and_local_names_are_rejected(): void
    {
        foreach (['127.0.0.1', 'localhost', 'https://10.1.1.1/api/status', 'printer.local', 'files.internal', 'shop.example:8443'] as $value) {
            $this->assertNull(DomainHost::normalize($value), $value);
        }
    }

    public function test_public_and_reserved_addresses_are_distinguished(): void
    {
        $this->assertTrue(DomainHost::isPublicAddress('93.184.216.34'));
        $this->assertFalse(DomainHost::isPublicAddress('127.0.0.1'));
        $this->assertFalse(DomainHost::isPublicAddress('10.0.0.8'));
        $this->assertFalse(DomainHost::isPublicAddress('169.254.169.254'));
        $this->assertFalse(DomainHost::isPublicAddress('::1'));
    }
}
