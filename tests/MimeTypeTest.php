<?php

namespace Laravel\Octane\Tests;

use Laravel\Octane\MimeType;
use PHPUnit\Framework\TestCase as BaseTestCase;

class MimeTypeTest extends BaseTestCase
{
    public function test_mime_type_lookup_is_case_insensitive()
    {
        $this->assertSame('image/jpeg', MimeType::get('jpg'));
        $this->assertSame('image/jpeg', MimeType::get('JPG'));
        $this->assertSame('image/jpeg', MimeType::get('Jpeg'));
        $this->assertSame('image/png', MimeType::get('PNG'));
        $this->assertSame('application/octet-stream', MimeType::get('unknown'));
    }
}
