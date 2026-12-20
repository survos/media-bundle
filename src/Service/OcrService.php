<?php

declare(strict_types=1);

namespace Survos\MediaBundle\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Ask image-server for image classification and hosted OCR in a single request. */
final class OcrService
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default::IMAGE_SERVER_URL)%')] private readonly ?string $imageServerUrl = null,
        private readonly int $httpTimeoutSeconds = 330,
        #[Autowire('%env(default::IMAGE_SERVER_API_TOKEN)%')] private readonly ?string $token = null,
    ) {
    }

    /**
     * Run image-server analysis with OCR. Exactly one of $filename, $url, $localFile must be set.
     *
     * @return array{
     *     text: ?string,             # Rusto-extracted text (trimmed), or null
     *     analysis: array<string,mixed>,  # full /v1/images/analyze response for richer flags
     *     durationMs: int,           # wall-clock of the HTTP call
     *     error: ?string             # human-readable reason when text === null
     * }
     */
    public function extract(
        ?string $filename = null,
        ?string $url = null,
        ?string $localFile = null,
        string $lang = 'eng',
    ): array {
        $start = microtime(true);

        $host = rtrim((string) $this->imageServerUrl, '/');
        if ('' === $host || !$this->token) {
            return $this->failure('Configure IMAGE_SERVER_URL and IMAGE_SERVER_API_TOKEN', $start);
        }

        $provided = array_filter([$filename, $url, $localFile], static fn ($v) => null !== $v && '' !== $v);
        if (1 !== count($provided)) {
            return $this->failure('pass exactly one of filename, url, localFile', $start);
        }

        try {
            if (null !== $localFile) {
                $response = $this->postUpload($host, $localFile, $lang);
            } else {
                $response = $this->postJson($host, [
                    'filename' => $filename,
                    'url' => $url,
                    'include_ocr_text' => true,
                    'run_ocr' => true,
                    'lang' => $lang,
                ]);
            }

            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                return $this->failure(sprintf('HTTP %d from %s', $status, $host), $start);
            }

            $body = $response->toArray(false);
            $text = $body['ocr']['text'] ?? null;
            if (!is_string($text)) {
                $text = null;
            } else {
                $text = trim($text);
                if ('' === $text) {
                    $text = null;
                }
            }

            return [
                'text' => $text,
                'analysis' => $body,
                'durationMs' => $this->elapsed($start),
                'error' => ($body['ocr']['performed'] ?? false) ? null : ($body['ocr']['reason'] ?? 'OCR unavailable'),
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('OcrService: {err}', ['err' => $e->getMessage()]);

            return $this->failure($e->getMessage(), $start);
        }
    }

    /** @param array<string,mixed> $payload */
    private function postJson(string $host, array $payload): object
    {
        return $this->httpClient->request('POST', $host.'/v1/images/analyze', [
            'json' => array_filter($payload, static fn ($v) => null !== $v && '' !== $v),
            'timeout' => $this->httpTimeoutSeconds,
            'auth_bearer' => $this->token,
        ]);
    }

    private function postUpload(string $host, string $localFile, string $lang): object
    {
        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new \RuntimeException('file not readable: '.basename($localFile));
        }

        // DataPart::fromPath lazily opens the file and keeps it readable for
        // the whole request lifecycle — we don't manage the handle ourselves
        // so Symfony HttpClient's rewind-on-retry works.
        $form = new FormDataPart([
            'file' => DataPart::fromPath($localFile),
            'include_ocr_text' => '1',
            'run_ocr' => '1',
            'lang' => $lang,
        ]);

        return $this->httpClient->request('POST', $host.'/v1/images/analyze', [
            'headers' => $form->getPreparedHeaders()->toArray(),
            'body' => $form->bodyToIterable(),
            'timeout' => $this->httpTimeoutSeconds,
            'auth_bearer' => $this->token,
        ]);
    }

    /** @return array{text: null, analysis: array<string,mixed>, durationMs: int, error: string} */
    private function failure(string $reason, float $start): array
    {
        return [
            'text' => null,
            'analysis' => [],
            'durationMs' => $this->elapsed($start),
            'error' => $reason,
        ];
    }

    private function elapsed(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }
}
