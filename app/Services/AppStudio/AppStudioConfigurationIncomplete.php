<?php

namespace App\Services\AppStudio;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** The saved form cannot become an app yet; carries every reason as code/field/severity (§4.5). */
final class AppStudioConfigurationIncomplete extends HttpException
{
    /** @param array<int,array{code:string,field:string,severity:string}> $issues */
    public function __construct(public readonly array $issues)
    {
        parent::__construct(422, 'configuration_incomplete');
    }
}
