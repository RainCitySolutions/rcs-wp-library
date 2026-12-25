<?php

declare(strict_types=1);

namespace RCS\WP;

use Override;
use RCS\WP\WordPressOptions;

/**
 * Implementation of WordPressOptions that provides realtime, current values
 * of options by reading and writing to the backing storage on each request.
 * 
 * @package CPRN\WordPress
 */
class RealtimeOptions extends WordPressOptions
{
    /**
     *
     * {@inheritDoc}
     */
    public function __construct(
        string $optionName,
        array $validKeys
    ) {
        parent::__construct($optionName, $validKeys);
    }

    #[Override]
    public function getValue(string $key): ?string
    {
        // force the options to be reloaded from stoarge
        parent::load(true);

        return parent::getValue($key);
    }

    #[Override]
    public function getValues(): array
    {
        // force the options to be reloaded from stoarge
        parent::load(true);

        return parent::getValues();
    }

    #[Override]
    public function setValue(string $key, string $value): bool
    {
        $result = parent::setValue($key, $value);

        if ($result) {
            parent::save();
        }

        return $result;
    }
}
