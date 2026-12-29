<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

/* For Psalm alone: FluentCRM names this class's two type parameters where it uses it, and declares neither. */

namespace FluentCrm\Framework\Support;

use ArrayAccess;

/**
 * @template TKey of array-key
 * @template TValue
 */
class Collection implements ArrayAccess, CanBeEscapedWhenCastToString, Enumerable
{
    /**
     * @return array<TKey, TValue>
     */
    public function all() {}
}
