<?php

declare(strict_types=1);

namespace EventImporter\Admin;

/** A tab that handles its own admin-post.php actions. */
interface ActionsProvider
{
    /** Called on admin init; register admin_post_* handlers here. */
    public function registerActions(): void;
}
