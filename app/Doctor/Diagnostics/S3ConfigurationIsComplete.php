<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class S3ConfigurationIsComplete extends Diagnostic
{
    public string $name = 'S3 configuration is complete';

    public string $group = 'storage';

    /**
     * The AWS environment variables, keyed by the filesystems.disks.s3 option that reads them.
     *
     * @var array<string, string>
     */
    private const array S3_VARIABLES = [
        'key'    => 'AWS_ACCESS_KEY_ID',
        'secret' => 'AWS_SECRET_ACCESS_KEY',
        'region' => 'AWS_DEFAULT_REGION',
        'bucket' => 'AWS_BUCKET',
    ];

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'half-configured' => Message::make(
                summary: 'The S3 configuration is incomplete: {variables} are empty.',
                remediation: 'Set all of AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_DEFAULT_REGION and AWS_BUCKET, or none of them.',
            ),
            'complete' => 'The S3 configuration is complete, or not used.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $empty = $this->emptyS3Variables();

        if ($empty !== []) {
            return $this->fail('half-configured', ['variables' => implode(', ', $empty)]);
        }

        return $this->pass('complete');
    }

    /**
     * The AWS variables left empty while at least one other is set.
     *
     * @return list<string>
     */
    private function emptyS3Variables(): array
    {
        $isSet = static fn (string $option): bool => is_string($value = config("filesystems.disks.s3.{$option}")) && $value !== '';

        // the region has a default, so only the key, secret or bucket show an intent to use S3
        if (!$isSet('key') && !$isSet('secret') && !$isSet('bucket')) {
            return [];
        }

        return array_values(array_filter(
            self::S3_VARIABLES,
            static fn (string $variable, string $option): bool => !$isSet($option),
            ARRAY_FILTER_USE_BOTH,
        ));
    }
}
