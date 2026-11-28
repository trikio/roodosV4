<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicCacheTest extends TestCase
{
    public function test_public_pages_have_no_cookies_and_cloudflare_may_keep_them(): void
    {
        $response = $this->get('http://autos.roodos.cl/robots.txt')->assertOk();

        $this->assertSame([], $response->headers->getCookies());
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('s-maxage=900', $response->headers->get('Cache-Control'));
    }

    public function test_redirects_are_cached_too(): void
    {
        $response = $this->get('http://www.roodos.cl/autos-toyota-usados')->assertRedirect('https://autos.roodos.cl/autos-toyota-usados');

        $this->assertStringContainsString('s-maxage=900', $response->headers->get('Cache-Control'));
    }

    public function test_contact_form_keeps_its_session_and_is_not_cached(): void
    {
        $response = $this->get('http://autos.roodos.cl/contacta-con-nosotros')->assertOk();

        $this->assertNotSame([], $response->headers->getCookies());
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
    }
}
