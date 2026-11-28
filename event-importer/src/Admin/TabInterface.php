<?php

declare(strict_types=1);

namespace EventImporter\Admin;

interface TabInterface
{
    public function id(): string;

    public function title(): string;

    /** Outputs the tab body. Capability is already checked by AdminPage. */
    public function render(): void;
}
