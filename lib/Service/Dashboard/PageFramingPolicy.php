<?php

/**
 * Buildiq Page Framing Policy
 *
 * What a built app's runtime page lets the browser do: the sites that may frame it when it is
 * embedded, and the device features its production version uses.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Dashboard
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-apps-embed-in-other-sites/specs/app-embedding/spec.md#requirement-only-listed-sites-can-frame-the-app-req-bqem-002
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Dashboard;

use OCA\Buildiq\Kernel\Contracts\DeviceFeaturesInterface;
use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PublishedApplicationProviderInterface;
use OCA\Buildiq\Service\EmbedOrigins;
use OCP\AppFramework\Http\FeaturePolicy;

/**
 * Answers which sites may frame a built app and which devices its page may use.
 *
 * @spec openspec/changes/archive/2026-11-24-apps-embed-in-other-sites/specs/app-embedding/spec.md#requirement-only-listed-sites-can-frame-the-app-req-bqem-002
 */
final class PageFramingPolicy {
	/**
	 * Constructor.
	 *
	 * @param PublishedApplicationProviderInterface|null $publishedApps    The published apps, to read a served app's device features.
	 * @param DeviceFeaturesInterface|null               $deviceFeatures   Turns device features into the page's feature policy.
	 * @param ManifestResolverServiceInterface|null      $manifestResolver Reads an app's embedding setting; null serves no embed.
	 * @param EmbedOrigins|null                          $embedOrigins     The sites an embedded app may be framed by; null serves no embed.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ?PublishedApplicationProviderInterface $publishedApps=null,
		private readonly ?DeviceFeaturesInterface $deviceFeatures=null,
		private readonly ?ManifestResolverServiceInterface $manifestResolver=null,
		private readonly ?EmbedOrigins $embedOrigins=null,
	) {
	}//end __construct()

	/**
	 * The sites an `embed=1` request for this app may be framed by: none when
	 * the request is no embed request or the app has embedding off.
	 *
	 * @param string $slug          The virtual app slug.
	 * @param bool   $embedRequested Whether the request carries `embed=1`.
	 *
	 * @return array<int,string> The origins.
	 *
	 * @spec openspec/changes/archive/2026-11-24-apps-embed-in-other-sites/specs/app-embedding/spec.md#requirement-only-listed-sites-can-frame-the-app-req-bqem-002
	 */
	public function embedOriginsFor(string $slug, bool $embedRequested): array {
		if ($embedRequested === false
			|| $this->manifestResolver === null
			|| $this->embedOrigins === null
		) {
			return [];
		}

		return $this->embedOrigins->allowedFor(application: $this->manifestResolver->findApplication(appSlug: $slug));
	}//end embedOriginsFor()

	/**
	 * The feature policy a built app's page needs: `'self'` for the devices its
	 * production version uses, or null to keep Nextcloud's default policy.
	 *
	 * The version's stored `deviceFeatures` are read; a version saved before
	 * they were stored has them derived from its manifest.
	 *
	 * @param string $slug The built app's slug.
	 *
	 * @return FeaturePolicy|null
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-signature-audio-and-location/specs/form-device-fields/spec.md#requirement-the-page-allows-only-the-devices-the-app-uses-req-bqsa-004
	 */
	public function deviceFeaturePolicy(string $slug): ?FeaturePolicy {
		if ($this->publishedApps === null || $this->deviceFeatures === null) {
			return null;
		}

		try {
			$applications = $this->publishedApps->getPublishedApplications();
		} catch (\Throwable) {
			// The page still renders; it only keeps Nextcloud's default policy.
			return null;
		}

		$version = $this->productionVersionOf(applications: $applications, slug: $slug);
		if ($version === null) {
			return null;
		}

		return $this->deviceFeatures->policyFor(features: $this->deviceFeaturesOf(version: $version));
	}//end deviceFeaturePolicy()

	/**
	 * The production version of the first published application with this slug that has one.
	 *
	 * @param array<mixed> $applications The published applications.
	 * @param string       $slug         The virtual app slug.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-signature-audio-and-location/specs/form-device-fields/spec.md#requirement-the-page-allows-only-the-devices-the-app-uses-req-bqsa-004
	 */
	private function productionVersionOf(array $applications, string $slug): ?array {
		foreach ($applications as $application) {
			if (($application['slug'] ?? null) === $slug && is_array($application['productionVersion'] ?? null) === true) {
				return $application['productionVersion'];
			}
		}

		return null;
	}//end productionVersionOf()

	/**
	 * The device features a version uses: its stored list, else derived from its manifest.
	 *
	 * @param array<string,mixed> $version The production version.
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/changes/archive/2026-11-24-forms-signature-audio-and-location/specs/form-device-fields/spec.md#requirement-the-page-allows-only-the-devices-the-app-uses-req-bqsa-004
	 */
	private function deviceFeaturesOf(array $version): array {
		if (array_key_exists('deviceFeatures', $version) === true) {
			return $this->deviceFeatures->normalise(features: $version['deviceFeatures']);
		}

		return $this->deviceFeatures->fromManifest(manifest: ($version['manifest'] ?? null));
	}//end deviceFeaturesOf()
}//end class
