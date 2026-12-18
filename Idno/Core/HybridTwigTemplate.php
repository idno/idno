<?php

/**
 * The old name of the template engine, kept as an alias so code that extends or type-checks `HybridTwigTemplate` still works.
 * Templates are drawn by `Idno\Core\DefaultTemplate`; new code uses that name. Do not rely on this alias being kept.
 */

namespace Idno\Core;

class_alias(DefaultTemplate::class, HybridTwigTemplate::class);
