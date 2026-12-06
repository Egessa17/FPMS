<?php

namespace Tests\Feature;

use App\Services\AuditLogger;
use Tests\TestCase;

class AuditTransactionTest extends TestCase
{
    public function test_audit_requires_a_business_transaction(): void
    {
        $this->expectException(\LogicException::class);
        app(AuditLogger::class)->record(null, 'test', 'synthetic');
    }
}
