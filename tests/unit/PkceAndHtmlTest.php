<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Tests\Unit;

use Espo\Modules\Office365Integration\OAuth\Pkce;
use Espo\Modules\Office365Integration\Util\Html;
use PHPUnit\Framework\TestCase;

class PkceAndHtmlTest extends TestCase
{
    public function testRfc7636AppendixBVector(): void
    {
        $this->assertSame(
            'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            Pkce::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk')
        );
    }

    public function testVerifierAndStateShape(): void
    {
        $verifier = Pkce::createVerifier();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9\-_]{43,128}$/', $verifier);
        $this->assertNotSame($verifier, Pkce::createVerifier());
        $this->assertSame(48, strlen(Pkce::createState()));
        $this->assertSame(64, strlen(Pkce::hashState('x')));
    }

    public function testHtmlToText(): void
    {
        $html = '<html><head><style>p{color:red}</style></head><body><p>Hi&nbsp;there &amp; welcome</p>' .
            '<ul><li>One</li><li>Two</li></ul><!-- c --><script>alert(1)</script>' .
            '<div>Join: <a href="https://x">https://x</a></div></body></html>';

        $this->assertSame("Hi there & welcome\n- One\n- Two\n\nJoin: https://x", Html::toText($html));
    }
}
