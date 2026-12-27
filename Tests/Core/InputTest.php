<?php

namespace Tests\Core {

    /** A page with no behavior of its own, to call `getInput()` on. */
    class DummyPage extends \Idno\Common\Page
    {
    }

    /** `getInput()`, on `Input` and on a page, answers the default given (null, false or true) when the request has no such input. */
    class InputTest extends \Tests\IdnoTestCase
    {

        public function testInputDefaults()
        {

            $this->assertNull(\Idno\Core\Input::getInput('nulltest', null), 'getInput should return null when this is specified as the default value and no input with the specified name is found.');
            $this->assertTrue(false === \Idno\Core\Input::getInput('falsetest', false), 'getInput should return false when this is specified as the default value and no input with the specified name is found.');
            $this->assertTrue(true === \Idno\Core\Input::getInput('truetest', true), 'getInput should return true when this is specified as the default value and no input with the specified name is found.');

            $page = new DummyPage();

            $this->assertNull($page->getInput('nulltest', null), 'getInput should return null when this is specified as the default value and no input with the specified name is found.');
            $this->assertTrue(false === $page->getInput('falsetest', false), 'getInput should return false when this is specified as the default value and no input with the specified name is found.');
            $this->assertTrue(true === $page->getInput('truetest', true), 'getInput should return true when this is specified as the default value and no input with the specified name is found.');
        }

    }

}
