<?php

/**
 * Tests for the helpers behind ApplicationVersionsController.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\CallerGroups;
use OCA\Buildiq\Service\PageCodePolicy;
use OCA\Buildiq\Service\RegisterSchemaIds;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The three small collaborators the versions controller reads through.
 */
class ApplicationVersionsCollaboratorsTest extends TestCase {

	/**
	 * Slugs resolve to the ids the mappers return.
	 *
	 * @return void
	 */
	public function testRegisterSchemaIdsResolveSlugsToIds(): void {
		$register = new Register();
		$register->setId(11);
		$schema = new Schema();
		$schema->setId(22);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->expects($this->once())->method('find')->with('versions', true, false)->willReturn($register);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->expects($this->once())->method('find')->with('application', [], true, false)->willReturn($schema);

		$ids = new RegisterSchemaIds(registerMapper: $registers, schemaMapper: $schemas);

		$this->assertSame(11, $ids->registerId('versions'));
		$this->assertSame(22, $ids->schemaId('application'));
	}//end testRegisterSchemaIdsResolveSlugsToIds()

	/**
	 * The caller's user, group test and group ids come from the session and group manager.
	 *
	 * @return void
	 */
	public function testCallerGroupsReadsUserAndGroups(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('ada');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('editors');
		$manager = $this->createMock(IGroupManager::class);
		$manager->method('isInGroup')->willReturnMap([['ada', 'admin', true], ['ada', 'other', false]]);
		$manager->method('getUserGroups')->with($user)->willReturn([$group]);

		$caller = new CallerGroups(userSession: $session, groupManager: $manager);

		$this->assertSame($user, $caller->user());
		$this->assertTrue($caller->isInGroup($user, 'admin'));
		$this->assertFalse($caller->isInGroup($user, 'other'));
		$this->assertSame(['editors'], $caller->groupIds($user));
	}//end testCallerGroupsReadsUserAndGroups()

	/**
	 * An anonymous request has no user.
	 *
	 * @return void
	 */
	public function testCallerGroupsHasNoUserWhenAnonymous(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);

		$caller = new CallerGroups(userSession: $session, groupManager: $this->createMock(IGroupManager::class));

		$this->assertNull($caller->user());
	}//end testCallerGroupsHasNoUserWhenAnonymous()

	/**
	 * Code stays refused without app config, and follows the setting with it.
	 *
	 * @return void
	 */
	public function testPageCodePolicyFollowsTheSetting(): void {
		$this->assertFalse((new PageCodePolicy())->isAllowed());

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueBool')->willReturn(true);
		$this->assertTrue((new PageCodePolicy(appConfig: $config))->isAllowed());

		$off = $this->createMock(IAppConfig::class);
		$off->method('getValueBool')->willReturn(false);
		$this->assertFalse((new PageCodePolicy(appConfig: $off))->isAllowed());
	}//end testPageCodePolicyFollowsTheSetting()

	/**
	 * A write that adds code is detected, one that does not is not.
	 *
	 * @return void
	 */
	public function testPageCodePolicyDetectsCodeChanges(): void {
		$policy = new PageCodePolicy();
		$plain = ['pages' => [['id' => 'a', 'config' => ['title' => 'x']]]];
		$withCode = ['pages' => [['id' => 'a', 'config' => ['code' => 'return 1;']]]];

		$this->assertFalse($policy->changesCode(before: $plain, after: $plain));
		$this->assertTrue($policy->changesCode(before: $plain, after: $withCode));
	}//end testPageCodePolicyDetectsCodeChanges()
}//end class
