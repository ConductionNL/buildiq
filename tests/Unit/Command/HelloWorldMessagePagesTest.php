<?php

/**
 * Unit tests for the seeded hello-world message pages.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Command
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Command;

use OCA\Buildiq\Command\HelloWorldMessagePages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The pages carry the register they were given and the ejected detail grid.
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
#[CoversClass(HelloWorldMessagePages::class)]
final class HelloWorldMessagePagesTest extends TestCase {

	/**
	 * The create page is a form over the register, with a title and a body field.
	 *
	 * @return void
	 */
	public function testTheCreatePageIsAFormOverTheRegister(): void {
		$page = (new HelloWorldMessagePages())->createPage(registerSlug: 'reg-1');

		self::assertSame(expected: 'MessageCreate', actual: $page['id']);
		self::assertSame(expected: '/messages/new', actual: $page['route']);
		self::assertSame(expected: 'form', actual: $page['type']);
		self::assertSame(expected: 'reg-1', actual: $page['config']['register']);
		self::assertSame(expected: 'create', actual: $page['config']['mode']);
		self::assertSame(expected: ['title', 'body'], actual: array_column($page['config']['fields'], 'key'));
		self::assertSame(
			expected: '/index.php/apps/openregister/api/objects/reg-1/hello-message',
			actual: $page['config']['submitEndpoint']
		);
	}//end testTheCreatePageIsAFormOverTheRegister()

	/**
	 * The detail page ejects its grid: a data and a related widget, each with its placement.
	 *
	 * @return void
	 */
	public function testTheDetailPageCarriesAnExplicitGrid(): void {
		$page = (new HelloWorldMessagePages())->detailPage(registerSlug: 'reg-1');
		$widgets = $page['config']['widgets'];

		self::assertSame(expected: 'detail', actual: $page['type']);
		self::assertSame(expected: ['data', 'related'], actual: array_column($widgets, 'id'));
		self::assertSame(expected: 'reg-1', actual: $widgets[0]['content']['register']);
		self::assertSame(expected: 3, actual: $widgets[0]['content']['columns']);
		self::assertInstanceOf(expected: stdClass::class, actual: $widgets[0]['content']['overrides']);
		self::assertSame(expected: ['title' => '', 'groups' => []], actual: $widgets[1]['content']);
		self::assertSame(expected: ['data', 'related'], actual: array_column($page['config']['layout'], 'widgetId'));
		self::assertSame(expected: [0, 6], actual: array_column($page['config']['layout'], 'gridY'));
	}//end testTheDetailPageCarriesAnExplicitGrid()
}//end class
