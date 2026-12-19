<?php

declare(strict_types=1);

use Lahatre\Library\Diagnostics\LibraryDiskAnswers;
use Laravel\Doctor\Facades\Doctor;
use Laravel\Doctor\Results\Status;

it('registers the library disk diagnostic', function (): void {
    expect(Doctor::registered())->toContain(LibraryDiskAnswers::class);
});

it('fails when the library disk root is not writable', function (): void {
    config([
        'filesystems.default'             => 'local',
        'library.disk'                    => 'library-probe',
        'filesystems.disks.library-probe' => ['driver' => 'local', 'root' => storage_path('missing-doctor-root')],
    ]);

    $result = app(LibraryDiskAnswers::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('library-disk-answers.unreachable');
});

it('passes when the library disk is writable, and skips when it is the default disk', function (): void {
    config([
        'filesystems.default'             => 'local',
        'library.disk'                    => 'library-probe',
        'filesystems.disks.library-probe' => ['driver' => 'local', 'root' => storage_path()],
    ]);
    expect(app(LibraryDiskAnswers::class)->check()->status)->toBe(Status::Pass);

    config(['library.disk' => 'local']);
    expect(app(LibraryDiskAnswers::class)->check()->status)->toBe(Status::Skip);
});
