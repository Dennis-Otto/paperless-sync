<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Command;

use OCA\PaperlessSync\Command\Explain;
use OCA\PaperlessSync\Tests\Doubles\LookedUpDocuments;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/** occ paperless_sync:explain, for an administrator with a shell. */
#[AllowMockObjectsWithoutExpectations]
final class ExplainTest extends TestCase {
	use LookedUpDocuments;

	private CommandTester $command;

	protected function setUp(): void {
		$this->connect(['excluded_tags' => 'Private']);
		$this->document(123, ['tags' => [5]]);
		$this->document(124);
		$this->command = new CommandTester(new Explain($this->lookup));
	}

	public function testTheLinesOfADocumentWithTheirSigns(): void {
		self::assertSame(Explain::ERRORS, $this->command->execute(['document' => 'P123'], ['capture_stderr_separately' => true]));
		self::assertSame("✓ Paperless has it: P123, Letter\n! It has the tag Private, which \"Additional excluded Paperless tags\" names, so it stays out.\n", $this->command->getDisplay(true));
		$this->service->run();
		self::assertSame(Explain::OK, $this->command->execute(['document' => '124']));
		self::assertStringContainsString('✓ Copy of paperless: Paperless/Archive/Letter [P124].pdf', $this->command->getDisplay());
	}

	public function testTheLinesAsJson(): void {
		self::assertSame(Explain::ERRORS, $this->command->execute(['document' => '123', '--output' => 'json']));
		/** @var array{document: int, lines: list<array<string, string>>} $answer */
		$answer = json_decode($this->command->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame([123, 'excluded_tags'], [$answer['document'], $answer['lines'][1]['setting']]);
		self::assertSame(Explain::FAILED, $this->command->execute(['document' => '123', '--output' => 'xml']));
	}

	public function testWhatIsNoDocumentAndAPaperlessThatIsDownFail(): void {
		self::assertSame(Explain::FAILED, $this->command->execute(['document' => 'Letter']));
		self::assertStringContainsString('Letter is no ID of a document, such as 123 or P123.', $this->command->getDisplay());
		$this->paperless->documentException = new RuntimeException('Paperless is down.');
		self::assertSame(Explain::FAILED, $this->command->execute(['document' => '123']));
		self::assertStringContainsString('Could not look up the document: Paperless is down.', $this->command->getDisplay());
	}
}
