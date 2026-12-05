<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Actions\Operations;

/**
 * One actor holds its share of the operation store. Only that actor is
 * refused; everyone else can still record approvals and keyed writes.
 */
final class OperationLimitReached extends \RuntimeException {}
