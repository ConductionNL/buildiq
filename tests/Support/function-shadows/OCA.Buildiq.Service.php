<?php

/**
 * Pass-through shadows of global functions for OCA\Buildiq\Service, switched by FunctionShadow.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Tests\Support\FunctionShadow;

if (function_exists('OCA\\Buildiq\\Service\\file_get_contents') === false) {
	/**
	 * Shadow of \file_get_contents().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function file_get_contents(mixed ...$args): mixed {
		return FunctionShadow::call('file_get_contents', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\glob') === false) {
	/**
	 * Shadow of \glob().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function glob(mixed ...$args): mixed {
		return FunctionShadow::call('glob', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\tempnam') === false) {
	/**
	 * Shadow of \tempnam().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function tempnam(mixed ...$args): mixed {
		return FunctionShadow::call('tempnam', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\preg_split') === false) {
	/**
	 * Shadow of \preg_split().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function preg_split(mixed ...$args): mixed {
		return FunctionShadow::call('preg_split', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\scandir') === false) {
	/**
	 * Shadow of \scandir().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function scandir(mixed ...$args): mixed {
		return FunctionShadow::call('scandir', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\fopen') === false) {
	/**
	 * Shadow of \fopen().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function fopen(mixed ...$args): mixed {
		return FunctionShadow::call('fopen', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\is_dir') === false) {
	/**
	 * Shadow of \is_dir().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function is_dir(mixed ...$args): mixed {
		return FunctionShadow::call('is_dir', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\file_exists') === false) {
	/**
	 * Shadow of \file_exists().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function file_exists(mixed ...$args): mixed {
		return FunctionShadow::call('file_exists', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\rename') === false) {
	/**
	 * Shadow of \rename().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function rename(mixed ...$args): mixed {
		return FunctionShadow::call('rename', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\file_put_contents') === false) {
	/**
	 * Shadow of \file_put_contents().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function file_put_contents(mixed ...$args): mixed {
		return FunctionShadow::call('file_put_contents', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\mkdir') === false) {
	/**
	 * Shadow of \mkdir().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function mkdir(mixed ...$args): mixed {
		return FunctionShadow::call('mkdir', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\class_exists') === false) {
	/**
	 * Shadow of \class_exists().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function class_exists(mixed ...$args): mixed {
		return FunctionShadow::call('class_exists', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\interface_exists') === false) {
	/**
	 * Shadow of \interface_exists().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function interface_exists(mixed ...$args): mixed {
		return FunctionShadow::call('interface_exists', $args);
	}
}

if (function_exists('OCA\\Buildiq\\Service\\method_exists') === false) {
	/**
	 * Shadow of \method_exists().
	 *
	 * @param mixed ...$args The call's arguments.
	 *
	 * @return mixed
	 */
	function method_exists(mixed ...$args): mixed {
		return FunctionShadow::call('method_exists', $args);
	}
}
