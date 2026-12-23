<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Service;

/**
 * The custom fields of Paperless that the archive path template names, through a rename there.
 *
 * The template names a field by its name, as the templates of Paperless do, and Paperless knows it by
 * an ID, which stays. So the app keeps the ID of each named field beside the names that it had, and a
 * run gives the template the new name of a renamed one: its values, and so the paths of the documents,
 * stay the same, while without it every run would stop at a field that Paperless doesn't have.
 *
 * - A new field with the former name of a renamed one doesn't take its place: no document has a value
 *   there yet, so every document would move.
 * - A name that a placeholder can't hold, with a slash or a brace, stays as the template has it, and
 *   the run stops as for a field that is gone (PathTemplateService::requireCustomFields()).
 *
 * @psalm-type KnownFields = array<array-key, list<string>>
 */
final class FollowedFields {
	/** The most names that the app keeps of a field: the last one, and earlier ones that a page that was open during the rename may still save. */
	private const MOST_NAMES = 10;

	/**
	 * @param string $template the template with the names that its fields have now
	 * @param KnownFields $known the fields to keep for the next run: the names of each by its ID, the last one first
	 * @param array<string, string> $renamed the new names of the renamed fields by those of the template before
	 */
	private function __construct(
		public readonly string $template,
		public readonly array $known,
		public readonly array $renamed,
	) {
	}

	/**
	 * @param KnownFields $known the fields that the last run kept
	 * @param array<string, string> $listed the names of the custom fields of Paperless by their IDs, every one of them
	 */
	public static function of(PathTemplateService $templates, string $template, array $known, array $listed): self {
		$kept = [];
		$renamed = [];
		foreach ($templates->customFieldNames($template) as $name) {
			$id = self::idOf($name, $known, $listed);
			if ($id === null) {
				// Paperless never had it, or no longer has it: requireCustomFields() says so.
				continue;
			}
			$kept[$id] = array_slice(array_values(array_unique([$listed[$id], ...($known[$id] ?? [])])), 0, self::MOST_NAMES);
			if ($listed[$id] !== $name) {
				$renamed[$name] = $listed[$id];
			}
		}

		return new self($renamed === [] ? $template : $templates->renameCustomFields($template, $renamed), $kept, $renamed);
	}

	/**
	 * The known fields that the template still names: one that an administrator took out of it is
	 * forgotten, so that the same name counts anew once it is added again.
	 *
	 * @param KnownFields $known
	 * @return KnownFields
	 */
	public static function stillNamed(PathTemplateService $templates, string $template, array $known): array {
		$named = $templates->customFieldNames($template);

		return array_filter($known, static fn (array $names): bool => array_intersect($names, $named) !== []);
	}

	/**
	 * The ID of the field that a name of the template stands for: the known one whose last name it
	 * is, or else the one that Paperless has of that name, or else a known one that had it earlier.
	 *
	 * @param KnownFields $known
	 * @param array<string, string> $listed
	 */
	private static function idOf(string $name, array $known, array $listed): ?string {
		$there = array_filter($known, static fn (array $names, int|string $id): bool => isset($listed[(string)$id]) && in_array($name, $names, true), ARRAY_FILTER_USE_BOTH);
		foreach ($there as $id => $names) {
			if ($names[0] === $name) {
				return (string)$id;
			}
		}
		$present = array_search($name, $listed, true);
		$id = $present !== false ? $present : array_key_first($there);

		return $id === null ? null : (string)$id;
	}
}
