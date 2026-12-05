<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\HomepageTypes;

use IdnoPlugins\HomepageTypes\Service\HomepageChoice;
use PHPUnit\Framework\TestCase;

final class HomepageChoiceTest extends TestCase
{
    /**
     * A form field that is not a list (a single value, or nothing) is no choice: an empty list is stored, which the home page reads as "list every
     * type". Catches: the setting being filled with `false` or with the text that was posted, a value the home page and the form do not expect.
     */
    public function testAFieldThatIsNotAListIsNoChoice(): void
    {
        $this->assertSame([], HomepageChoice::kept('photos', ['photos', 'statusupdates']));
        $this->assertSame([], HomepageChoice::kept(null, ['photos']));
        $this->assertSame([], HomepageChoice::kept(['no-such-type'], ['photos']));
    }

    /**
     * Only the site's own content types are kept, each once, in the order sent. Catches: a request filling the setting with names the home page reads
     * on every visit.
     */
    public function testOnlyKnownTypesAreKeptOnceInTheOrderSent(): void
    {
        $this->assertSame(['statusupdates', 'photos'], HomepageChoice::kept(['statusupdates', 'x', 'photos', 'statusupdates', ['photos'], 7], ['photos', 'statusupdates']));
    }
}
