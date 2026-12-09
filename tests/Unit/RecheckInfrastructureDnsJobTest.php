<?php

namespace Tests\Unit;

use App\Jobs\RecheckInfrastructureDnsJob;
use Tests\TestCase;

class RecheckInfrastructureDnsJobTest extends TestCase
{
    public function test_ssl_retry_wait_is_short_when_proxy_is_busy(): void
    {
        $this->assertSame(30, RecheckInfrastructureDnsJob::proxySslRetryWaitSeconds(
            'Проксі зараз зайнятий іншим доменом — повторіть.',
        ));
        $this->assertSame(60, RecheckInfrastructureDnsJob::proxySslRetryWaitSeconds('WAIT_DNS until nameservers'));
        $this->assertSame(60, RecheckInfrastructureDnsJob::proxySslRetryWaitSeconds(''));
        $this->assertSame(480, RecheckInfrastructureDnsJob::proxySslRetryWaitSeconds('rate limited'));
    }
}
