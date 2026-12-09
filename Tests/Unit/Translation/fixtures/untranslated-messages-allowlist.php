<?php

declare(strict_types=1);

/**
 * The messages a page shows that are written in the code as plain text and are not translated: for each file (project-relative)
 * the text of the message as it is written, with the reason it needs no translation. A message that says something to a reader
 * never belongs here (it goes through the class's translation); only text that is the same in every language does.
 * Tests\Unit\Translation\UntranslatedMessagesTest fails for a message that is neither translated nor listed, and for an entry
 * that matches none.
 *
 * @return array<string, array<string, string>> file => (the message as written, quotes included => reason)
 */
return [];
