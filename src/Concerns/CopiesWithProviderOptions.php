<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

/**
 * For values that an application keeps and sends again, such as messages.
 */
trait CopiesWithProviderOptions
{
    /**
     * A copy with these options added to the ones already set. An option that
     * is given again is replaced. The original does not change.
     *
     * @param  array<string, mixed>  $options
     */
    public function copyWithProviderOptions(array $options): static
    {
        $copy = clone $this;
        $copy->providerOptions = array_replace($this->providerOptions, $options);

        return $copy;
    }
}
