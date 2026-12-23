<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PaperlessSync\Tests\Unit\Service;

use OCA\PaperlessSync\Service\FollowedFields;
use OCA\PaperlessSync\Service\PathTemplateService;
use OCA\PaperlessSync\Tests\Doubles\InMemoryConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The custom fields that the path template names, by their IDs through a rename in Paperless; SyncServiceTest has what the runs do with them. */
final class FollowedFieldsTest extends TestCase {
	use InMemoryConfiguration;

	/**
	 * @param array<array-key, list<string>> $known
	 * @param array<string, string> $listed
	 * @param array<array-key, list<string>> $kept
	 * @param array<string, string> $renamed
	 */
	#[DataProvider('renames')]
	public function testTheTemplateFollowsItsFields(string $template, array $known, array $listed, string $followed, array $kept, array $renamed): void {
		$fields = FollowedFields::of(new PathTemplateService(), $template, $known, $listed);

		self::assertSame([$followed, $kept, $renamed], [$fields->template, $fields->known, $fields->renamed]);
	}

	/** @return iterable<string, array{string, array<array-key, list<string>>, array<string, string>, string, array<array-key, list<string>>, array<string, string>}> */
	public static function renames(): iterable {
		$template = '{{ custom_fields.Nr }}/{{ title }}';
		yield 'a field keeps its name, and its ID beside it' => [$template, [], ['7' => 'Nr', '8' => 'Kunde'], $template, [7 => ['Nr']], []];
		yield 'a renamed field stays' => [$template, [7 => ['Nr']], ['7' => 'Nummer'], '{{ custom_fields.Nummer }}/{{ title }}', [7 => ['Nummer', 'Nr']], ['Nr' => 'Nummer']];
		yield 'a new field with the former name takes no place, as no document has a value there' => [$template, [7 => ['Nr']], ['7' => 'Nummer', '9' => 'Nr'], '{{ custom_fields.Nummer }}/{{ title }}', [7 => ['Nummer', 'Nr']], ['Nr' => 'Nummer']];
		yield 'a page that was open during the rename saved the former name' => [$template, [7 => ['Nummer', 'Nr']], ['7' => 'Nummer'], '{{ custom_fields.Nummer }}/{{ title }}', [7 => ['Nummer', 'Nr']], ['Nr' => 'Nummer']];
		yield 'a field that has the name now comes before one that had it' => [$template, [7 => ['Nummer', 'Nr']], ['7' => 'Nummer', '9' => 'Nr'], $template, [9 => ['Nr']], []];
		yield 'two fields that change their names' => ['{{ custom_fields.A }}/{{custom_fields.B}}', [1 => ['A'], 2 => ['B']], ['1' => 'B', '2' => 'A'], '{{ custom_fields.B }}/{{ custom_fields.A }}', [1 => ['B', 'A'], 2 => ['A', 'B']], ['A' => 'B', 'B' => 'A']];
		yield 'a field that is gone is forgotten, and the run names it' => [$template, [7 => ['Nr']], ['8' => 'Kunde'], $template, [], []];
		yield 'a field that Paperless never had' => [$template, [], ['8' => 'Kunde'], $template, [], []];
		yield 'a template without a field' => ['{{ title }}', [7 => ['Nr']], ['7' => 'Nummer'], '{{ title }}', [], []];
	}

	/** @param array<string, string> $names */
	#[DataProvider('placeholders')]
	public function testAPlaceholderTakesTheNewName(string $template, array $names, string $expected): void {
		self::assertSame($expected, (new PathTemplateService())->renameCustomFields($template, $names));
	}

	/** @return iterable<string, array{string, array<string, string>, string}> */
	public static function placeholders(): iterable {
		yield 'after a dot, and every other placeholder stays' => ['{{ title }} {{custom_fields. Nr }} {{ custom_fields.Kunde }}', ['Nr' => 'Rechnung Nr.', 'title' => 'x'], '{{ title }} {{ custom_fields.Rechnung Nr. }} {{ custom_fields.Kunde }}'];
		yield 'in quotes, with its default' => ['{{ custom_fields|get_cf_value(\'Nr\', "ohne") }}', ['Nr' => 'Nummer'], '{{ custom_fields|get_cf_value(\'Nummer\', "ohne") }}'];
		yield 'a name with the quotes of the placeholder takes the others' => ['{{ custom_fields|get_cf_value("Nr") }}', ['Nr' => '12" Regal'], '{{ custom_fields|get_cf_value(\'12" Regal\') }}'];
		yield 'and the other way round' => ['{{ custom_fields|get_cf_value(\'Nr\') }}', ['Nr' => 'Robin\'s Nr'], '{{ custom_fields|get_cf_value("Robin\'s Nr") }}'];
		yield 'a name with both kinds of quotes fits after a dot alone' => ['{{ custom_fields.Nr }} {{ custom_fields|get_cf_value("Nr") }}', ['Nr' => '12" \'alt\''], '{{ custom_fields.12" \'alt\' }} {{ custom_fields|get_cf_value("Nr") }}'];
		yield 'a slash would make a folder' => ['{{ custom_fields.Nr }}', ['Nr' => 'Nr/Jahr'], '{{ custom_fields.Nr }}'];
		yield 'a brace would end the placeholder' => ['{{ custom_fields.Nr }}', ['Nr' => 'Nr}'], '{{ custom_fields.Nr }}'];
	}

	public function testAKnownFieldIsForgottenOnceTheTemplateNamesItNoMore(): void {
		self::assertSame([7 => ['Nummer', 'Nr']], FollowedFields::stillNamed(new PathTemplateService(), '{{ custom_fields.Nr }}', [7 => ['Nummer', 'Nr'], 8 => ['Kunde']]));
	}

	/** Beside the settings, the app keeps the fields; a save without the field and another connection forget them, and a value that someone changed by hand counts as none. */
	public function testTheAppKeepsTheFieldsUntilTheTemplateOrTheConnectionChanges(): void {
		$service = $this->configService();
		$service->save(['path_template' => '{{ custom_fields.Nr }} [P{{ id }}]'] + self::validSettings(), 'token');
		$fields = static fn (): FollowedFields => FollowedFields::of(new PathTemplateService(), '{{ custom_fields.Nr }}', [], ['7' => 'Nr']);

		$service->keepFields($fields());
		self::assertSame([7 => ['Nr']], $service->knownFields());
		$service->save(['excluded_tags' => 'Privat']);
		self::assertSame([7 => ['Nr']], $service->knownFields(), 'Another setting changes nothing.');
		$service->save([], 'another token');
		self::assertSame([], $service->knownFields(), 'Another Paperless may give the ID to another field.');
		$service->keepFields($fields());
		$service->save(['path_template' => '{{ title }} [P{{ id }}]']);
		self::assertSame([], $service->knownFields());

		$this->settings['known_custom_fields'] = '{"7":"Nr","8":[],"9":["Kunde",3]}';
		self::assertSame([9 => ['Kunde']], $this->configService()->knownFields());
	}

	/** An administrator may save another template while a run goes on: only the name of the renamed field changes in it. */
	public function testATemplateThatChangedDuringARunKeepsItsOtherParts(): void {
		$service = $this->configService();
		$this->settings['path_template'] = '{{ created_year }}/{{ custom_fields.Nr }}';

		$service->keepFields(FollowedFields::of(new PathTemplateService(), '{{ custom_fields.Nr }}/{{ title }}', [7 => ['Nr']], ['7' => 'Nummer']));

		self::assertSame('{{ created_year }}/{{ custom_fields.Nummer }}', $this->settings['path_template']);
		$this->settings['path_template'] = '{{ title }}';
		$service->keepFields(FollowedFields::of(new PathTemplateService(), '{{ custom_fields.Nr }}', [7 => ['Nr']], ['7' => 'Nummer']));
		self::assertSame('{{ title }}', $this->settings['path_template'], 'A template without the field stays as it is.');
	}
}
