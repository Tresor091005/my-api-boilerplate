<?php

declare(strict_types=1);

namespace Lahatre\Library\Diagnostics;

use Illuminate\Support\Facades\Storage;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;
use RuntimeException;
use Throwable;

class LibraryDiskAnswers extends Diagnostic
{
    public string $name = 'Library disk answers';

    public string $group = 'storage';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'disk-missing' => Message::make(
                summary: 'The disk [{disk}] used by the application is not configured.',
                remediation: 'Define it in config/filesystems.php or change the variable that selects it (LIBRARY_DISK).',
            ),
            'unreachable' => Message::make(
                summary: 'The application cannot use the disk [{disk}].',
                remediation: 'Check the disk root, credentials and network access.',
            ),
            'nothing-more' => 'The library uses the default disk, which Doctor already checks.',
            'reachable'    => 'Every disk the application writes to answers.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $disks = array_values(array_unique(array_filter(
            [(string) config('library.disk')],
            static fn (string $disk): bool => $disk !== '' && $disk !== config('filesystems.default'),
        )));

        if ($disks === []) {
            return $this->skip('nothing-more');
        }

        foreach ($disks as $disk) {
            $configuration = config("filesystems.disks.{$disk}");

            if (!is_array($configuration)) {
                return $this->fail('disk-missing', ['disk' => $disk]);
            }

            try {
                $this->probe($disk, $configuration);
            } catch (Throwable $exception) {
                return $this->fail('unreachable', ['disk' => $disk])->withDetails($exception->getMessage());
            }
        }

        return $this->pass('reachable');
    }

    /**
     * Probe a disk the way the built-in filesystem diagnostic does.
     *
     * @param  array<string, mixed>  $configuration
     */
    private function probe(string $disk, array $configuration): void
    {
        if (($configuration['driver'] ?? null) !== 'local') {
            Storage::disk($disk)->exists('.laravel-doctor');

            return;
        }

        $root = $configuration['root'] ?? null;

        if (!is_string($root) || $root === '') {
            throw new RuntimeException('The local disk root is not configured.');
        }

        if (!is_dir($root) || !is_writable($root)) {
            throw new RuntimeException(sprintf('The local disk root [%s] is not writable.', $root));
        }
    }
}
