<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Command;

use OCA\PaperlessSync\Model\DocumentLine;
use OCA\PaperlessSync\Model\RunError;
use OCA\PaperlessSync\Service\DocumentLookup;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ paperless_sync:explain: where the copies of a document are, and why there is none, as "Look up
 * a document" of the settings page says it.
 */
final class Explain extends Base {
	private const SIGNS = [DocumentLine::FINE => '✓', DocumentLine::NOTE => '!', DocumentLine::ERROR => '✗'];

	/** @psalm-suppress PossiblyUnusedMethod */
	public function __construct(
		private DocumentLookup $lookup,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('paperless_sync:explain')
			->setDescription('Say where the copies of a document are, and why there is none')
			->setHelp(<<<'HELP'
				It reads Paperless and changes nothing: the lines name the copies, what the next run
				changes, and the setting that keeps the document out.

				Exit codes: 0 every copy is as it should be, 1 a line says what is different, 2 the
				command failed.
				HELP)
			->addArgument('document', InputArgument::REQUIRED, 'The ID of the document in Paperless, such as 123 or P123, or its address there');
		$this->addOutputOption();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$format = $this->outputFormat($input, $output);
		if ($format === null) {
			return self::FAILED;
		}
		$argument = $input->getArgument('document');
		$documentId = DocumentLookup::id($argument);
		if ($documentId === null) {
			$this->error($output, "{$argument} is no ID of a document, such as 123 or P123.");
			return self::FAILED;
		}
		try {
			$lines = $this->lookup->of($documentId);
		} catch (\Throwable $exception) {
			$this->error($output, 'Could not look up the document: ' . RunError::of($exception)->message());
			return self::FAILED;
		}
		if ($format !== 'plain') {
			$this->writeJson($output, [
				'document' => $documentId,
				'lines' => array_map(static fn (DocumentLine $line): array => ['status' => $line->status, 'message' => $line->text->message(), 'setting' => $line->text->setting], $lines),
			], $format);
		} else {
			foreach ($lines as $line) {
				$this->line($output, self::SIGNS[$line->status] . ' ' . $line->text->message());
			}
		}

		return array_filter($lines, static fn (DocumentLine $line): bool => $line->status !== DocumentLine::FINE) === [] ? self::OK : self::ERRORS;
	}
}
