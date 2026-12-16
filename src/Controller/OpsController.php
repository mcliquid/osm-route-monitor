<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Ops\Exporter;

final class OpsController
{
    public function __construct(private readonly Exporter $exporter)
    {
    }

    /** @param array<string,string> $params */
    public function export(Request $request, array $params = []): Response
    {
        $result = $this->exporter->export();
        $body = (string) file_get_contents($result['path']);
        if (is_file($result['path'])) {
            unlink($result['path']);
        }

        return Response::download($body, 'application/zip', $result['filename']);
    }
}
