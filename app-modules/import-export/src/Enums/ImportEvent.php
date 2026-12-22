<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

enum ImportEvent: string
{
    case ChangeLayout = 'change_layout';
    case Check = 'check';
    case Confirm = 'confirm';
    case Resume = 'resume';
    case Cancel = 'cancel';
    case Finish = 'finish';
    case Fail = 'fail';
}
