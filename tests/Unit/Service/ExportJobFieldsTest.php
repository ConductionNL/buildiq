<?php

/**
 * Unit tests for ExportJobFields.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Buildiq\Service\ExportJobFields;
use OCA\Buildiq\Service\ExportRequestSanitiser;
use OCA\Buildiq\Service\MobileProjectWriter;
use OCA\Buildiq\Support\UuidV4;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The record fields an export submit payload turns into.
 */
#[CoversClass(ExportJobFields::class)]
#[UsesClass(ExportRequestSanitiser::class)]
#[UsesClass(MobileProjectWriter::class)]
#[UsesClass(UuidV4::class)]
final class ExportJobFieldsTest extends TestCase {

	/**
	 * A GitHub export is private unless the payload says otherwise, and unset fields stay null.
	 *
	 * @return void
	 */
	public function testGithubFieldsDefaultToPrivateAndNull(): void {
		$fields = (new ExportJobFields())->githubFields(payload: ['githubOrg' => 'acme', 'githubCredentialId' => 'cred-1']);

		self::assertSame('acme', $fields['githubOrg']);
		self::assertNull($fields['githubRepo']);
		self::assertSame('private', $fields['githubVisibility']);
		self::assertSame('cred-1', $fields['githubCredentialId']);
	}//end testGithubFieldsDefaultToPrivateAndNull()

	/**
	 * The application fields are strings, empty when the payload leaves them out.
	 *
	 * @return void
	 */
	public function testApplicationFieldsAreStrings(): void {
		$fields = (new ExportJobFields())->applicationFields(payload: ['applicationUuid' => 'uuid-1', 'applicationVersion' => '1.2.0']);

		self::assertSame('uuid-1', $fields['applicationUuid']);
		self::assertSame('1.2.0', $fields['applicationVersion']);
		self::assertIsString($fields['applicationVersionSlug']);
	}//end testApplicationFieldsAreStrings()

	/**
	 * The content fields default to a zip export with the licence and an empty log, and only a server export bundles the server.
	 *
	 * @return void
	 */
	public function testContentFieldsDefaultsAndServerBundle(): void {
		$fields = new ExportJobFields();

		$zip = $fields->contentFields(payload: []);
		self::assertFalse($zip['includeSeedData']);
		self::assertFalse($zip['includeServerBundle']);
		self::assertFalse($zip['includeMobileProject']);
		self::assertSame('', $zip['mobileBundleId']);
		self::assertSame('EUPL-1.2', $zip['license']);
		self::assertSame([], $zip['log']);

		$server = $fields->contentFields(payload: ['target' => 'server']);
		self::assertTrue($server['includeServerBundle']);
		self::assertFalse($fields->contentFields(payload: ['target' => 'server', 'includeServerBundle' => false])['includeServerBundle']);
	}//end testContentFieldsDefaultsAndServerBundle()

	/**
	 * A mobile bundle id is kept when it is valid and refused with a message that names it when it is not.
	 *
	 * @return void
	 */
	public function testMobileBundleIdIsValidated(): void {
		$fields = new ExportJobFields();

		$chosen = $fields->contentFields(payload: ['includeMobileProject' => true, 'mobileBundleId' => ' nl.example.app ']);
		self::assertTrue($chosen['includeMobileProject']);
		self::assertSame('nl.example.app', $chosen['mobileBundleId']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The bundle id "Not Valid" is not valid');
		$fields->contentFields(payload: ['includeMobileProject' => true, 'mobileBundleId' => 'Not Valid']);
	}//end testMobileBundleIdIsValidated()

	/**
	 * A UUID is canonical v4 and two calls differ.
	 *
	 * @return void
	 */
	public function testUuidIsCanonicalAndUnique(): void {
		$fields = new ExportJobFields();
		$first = $fields->uuid();

		self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first);
		self::assertNotSame($first, $fields->uuid());
	}//end testUuidIsCanonicalAndUnique()

	/**
	 * The save options name the register, the schema and the job UUID.
	 *
	 * @return void
	 */
	public function testSaveOptionsCarryTargetAndUuid(): void {
		$options = (new ExportJobFields())->saveOptions(uuid: 'job-1', target: new ObjectFindTarget(register: 'buildiq', schema: 'export-job'));

		self::assertSame('job-1', $options->uuid);
		self::assertSame('buildiq', $options->target->register);
		self::assertSame('export-job', $options->target->schema);
	}//end testSaveOptionsCarryTargetAndUuid()
}//end class
