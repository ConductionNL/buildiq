<?php

/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2027 Conduction B.V.
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\AppInfo
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/reference-cards/specs/reference-cards/spec.md#requirement-links-to-built-apps-and-buildiq-pages-show-reference-cards
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * Reads src/manifest.json and the register fragments and asserts the reference card declarations.
 */
class ReferenceCardsDeclarationTest extends TestCase
{

    /**
     * The decoded file of the app root.
     *
     * @param string $relative Path relative to the app root.
     *
     * @return array<string, mixed>
     */
    private function json(string $relative): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/'.$relative), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }//end json()

    /**
     * Picking from the Buildiq entry: the manifest asks for a picker over built apps, which have a detail page and a deep link.
     *
     * @return void
     */
    public function testThePickerOffersBuiltAppsThatHaveADetailPageAndADeepLink(): void
    {
        $manifest = $this->json('src/manifest.json');

        $this->assertSame(['built-app'], $manifest['references']['picker']['schemas']);
        $detailSchemas = [];
        foreach ($manifest['pages'] as $page) {
            if (($page['type'] ?? '') === 'detail' && str_contains((string) ($page['route'] ?? ''), ':objectId') === true) {
                $detailSchemas[] = $page['config']['schema'];
            }
        }

        $this->assertContains('built-app', $detailSchemas);
        $this->assertSame('/apps/buildiq/applications/{uuid}', $manifest['deepLinks'][0]['urlTemplate']);
    }//end testThePickerOffersBuiltAppsThatHaveADetailPageAndADeepLink()

    /**
     * Pages that should not give page cards are excluded, each names a page that exists, and the list page keeps its card.
     *
     * @return void
     */
    public function testExcludedPagesExistAndTheListPageKeepsItsCard(): void
    {
        $manifest = $this->json('src/manifest.json');
        $ids      = array_column($manifest['pages'], 'id');
        $excluded = $manifest['references']['excludePages'];

        $this->assertNotSame([], $excluded);
        foreach ($excluded as $id) {
            $this->assertContains($id, $ids, $id.' is excluded from page cards but is no page');
        }

        $this->assertNotContains('VirtualApps', $excluded, 'the /applications page gives a page card');
    }//end testExcludedPagesExistAndTheListPageKeepsItsCard()

    /**
     * The Application schema carries a card with a title property of its own and at most three summary properties.
     *
     * @return void
     */
    public function testTheApplicationSchemaCarriesACard(): void
    {
        $base     = $this->json('lib/Settings/openbuild_register.json')['components']['schemas']['Application'];
        $fragment = $this->json('lib/Settings/register.d/89-reference-cards.json')['components']['schemas']['Application'];
        $card     = $fragment['configuration']['x-openregister-card'];
        $known    = array_keys($base['properties']);

        $this->assertContains($card['titleProperty'], $known);
        $this->assertLessThanOrEqual(3, count($card['summary']));
        foreach ($card['summary'] as $property) {
            $this->assertContains($property, $known, 'summary property '.$property);
        }
    }//end testTheApplicationSchemaCarriesACard()

    /**
     * The schema moves above every other version, and the card fragment merges last.
     *
     * @return void
     */
    public function testTheCardVersionIsAboveEveryOtherAndTheFragmentMergesLast(): void
    {
        $files = glob(dirname(__DIR__, 3).'/lib/Settings/register.d/*.json');
        $this->assertIsArray($files);
        sort($files);

        $highest = $this->json('lib/Settings/openbuild_register.json')['components']['schemas']['Application']['version'];
        foreach ($files as $file) {
            if (basename($file) === '89-reference-cards.json') {
                continue;
            }

            $version = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['components']['schemas']['Application']['version'] ?? null;
            if ($version !== null && version_compare($version, $highest, '>') === true) {
                $highest = $version;
            }
        }

        $mine = $this->json('lib/Settings/register.d/89-reference-cards.json')['components']['schemas']['Application']['version'];
        $this->assertTrue(version_compare($mine, $highest, '>'), 'the card version must move above '.$highest);
        $this->assertSame('89-reference-cards.json', basename((string) end($files)), 'the card fragment must merge last');
    }//end testTheCardVersionIsAboveEveryOtherAndTheFragmentMergesLast()

}//end class
