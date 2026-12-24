<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BASE3 Framework.
 *
 * BASE3 Framework is a lightweight, modular PHP framework for scalable
 * and maintainable web applications. Built for extensibility,
 * performance, and modern development, it can run standalone or
 * integrate as a subsystem within a host system.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 * https://github.com/ddbase3/Base3Framework
 **********************************************************************/

namespace Base3\Core\Usermanager;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Authorization\Api\IFeature;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\CoreFoundation\Usermanager\Api\IGroup;
use Base3\CoreFoundation\Usermanager\Group;
use Base3\CoreFoundation\Usermanager\User;
use Base3\CoreFoundation\Usermanager\Api\IAudienceCatalog;
use InvalidArgumentException;

/**
 * Owns BASE3 logical audience settings for the active BASE3 host; never writes native host RBAC.
 */
final class AudienceCatalog implements IAudienceCatalog {

	public const DEFAULT_SETTINGS_GROUP = 'base3_audiences';

	/**
	 * The host supplies its established settings addresses and the existing eligibility
	 * of default groups. No settings are copied or migrated by this service.
	 * @param list<string> $defaultGroupSources Eligible editable group sources (managed, code)
	 */
	public function __construct(
		private readonly ISettingsStore $settings,
		private readonly IClassMap $classMap,
		private readonly UserCriterionEvaluator $evaluator,
		private readonly string $settingsGroup = self::DEFAULT_SETTINGS_GROUP,
		private readonly string $groupSettingsName = 'authorization_groups',
		private readonly ?string $featureSettingsGroup = null,
		private readonly string $featureSettingsName = 'authorization_features',
		private readonly array $defaultGroupSources = ['managed']
	) {}

	/* Implementation of IAudienceCatalog */

	public function groupNames(): array {
		return array_map(static fn(array $entry): string => (string)$entry['group']->name, $this->getGroupEntries());
	}

	public function validateAudience(array $expression): void {
		$this->evaluator->validate($expression, $this->groupNames());
	}

	public function matchesAudience(?User $user, array $expression): bool {
		$entries = $this->getGroupEntries();
		$names = array_map(static fn(array $entry): string => (string)$entry['group']->name, $entries);
		$this->evaluator->validate($expression, $names);
		$groups = $this->effectiveGroups($user, $entries);

		return $this->evaluator->matches(
			$user,
			$expression,
			array_map(static fn(Group $group): string => (string)$group->name, $groups)
		);
	}

	/**
	 * Lists code-defined and host-managed logical BASE3 groups without mixing in native host roles.
	 * @return list<array{group:Group,source:string,editable:bool,criteria:array,codeCriteria:array,configuredCriteria:array}>
	 * @throws InvalidArgumentException On conflicting names or malformed persisted definitions
	 */
	public function getGroupEntries(): array {
		$config = $this->groupSettings();
		$entries = [];
		foreach ($this->codeGroups() as $name => $definition) {
			$fixed = $definition->getCriteria();
			$configured = $definition->isEditable() ? ($config['criteria'][$name] ?? []) : [];
			if (!is_array($fixed) || !is_array($configured)) {
				throw new InvalidArgumentException('Invalid code-owned group criteria.');
			}
			$this->evaluator->validate($fixed);
			$this->evaluator->validate($configured);
			$effective = $fixed === [] ? $configured : ($configured === [] ? $fixed : ['any' => [$fixed, $configured]]);
			$entries[$name] = [
				'group' => $definition->getGroup(),
				'source' => 'code',
				'editable' => $definition->isEditable(),
				'criteria' => $effective,
				'codeCriteria' => $fixed,
				'configuredCriteria' => $configured
			];
		}
		foreach ($config['groups'] ?? [] as $name => $item) {
			if (!is_string($name) || !$this->validGroupName($name) || isset($entries[$name]) || !is_array($item)
				|| !is_string($item['description'] ?? null) || !is_array($item['criteria'] ?? null)) {
				throw new InvalidArgumentException('Invalid managed BASE3 group.');
			}
			$this->evaluator->validate($item['criteria']);
			$entries[$name] = [
				'group' => Group::fromArray([
					'id' => $name,
					'name' => $name,
					'info' => $item['description'],
					'archive' => 0
				]),
				'source' => 'managed',
				'editable' => true,
				'criteria' => $item['criteria'],
				'codeCriteria' => [],
				'configuredCriteria' => $item['criteria']
			];
		}
		ksort($entries);
		return array_values($entries);
	}

	/**
	 * @return list<Group> Logical groups exposed by the active host
	 */
	public function getGroups(): array {
		return array_column($this->getGroupEntries(), 'group');
	}

	/**
	 * Returns the trusted user's effective BASE3 logical groups for feature audiences.
	 * Fixed code-membership and editable criteria are OR-combined, and invalid matches deny.
	 * @param User|null $user Authoritative host user or anonymous subject
	 * @return list<string> Logical BASE3 group names, not native group IDs
	 */
	public function getEffectiveGroups(?User $user): array {
		return array_map(static fn(Group $group): string => (string)$group->name, $this->getGroupsForUser($user));
	}

	/**
	 * @param User|null $user Trusted host identity
	 * @return list<Group> Effective logical groups from the same membership evaluation
	 * @throws \Throwable On unavailable or invalid audience data
	 */
	public function getGroupsForUser(?User $user): array {
		return $this->effectiveGroups($user, $this->getGroupEntries());
	}

	/**
	 * Reads the optional, nonprivileged fallback group name.
	 * @return string Existing configured fallback or empty string
	 */
	public function getDefaultGroup(): string {
		return trim((string)($this->groupSettings()['default_group'] ?? ''));
	}

	/**
	 * Atomically replaces all editable BASE3 group expressions in one settings dataset.
	 * @param array<string,array> $rules Expressions for editable known groups
	 * @param string $defaultGroup Optional nonprivileged fallback group
	 * @return void
	 * @throws InvalidArgumentException For unknown groups, unsafe fallback or invalid expression
	 * @sideeffects Writes only the configured BASE3 audience settings group, not native host groups
	 */
	public function replaceGroups(array $rules, string $defaultGroup): void {
		$config = $this->groupSettings();
		$entries = $this->getGroupEntries();
		$editable = [];
		foreach ($entries as $entry) {
			if ($entry['editable']) $editable[(string)$entry['group']->name] = $entry['source'];
		}
		$defaultGroup = trim($defaultGroup);
		if ($defaultGroup !== '') {
			$eligible = false;
			foreach ($entries as $entry) {
				if ((string)$entry['group']->name === $defaultGroup && $this->defaultGroupEligible($entry)) {
					$eligible = true;
					break;
				}
			}
			if (!$eligible) {
				throw new InvalidArgumentException('Invalid BASE3 fallback group.');
			}
		}
		foreach ($rules as $name => $expression) {
			if (!is_string($name) || !isset($editable[$name]) || !is_array($expression)) {
				throw new InvalidArgumentException('Unknown or locked BASE3 group.');
			}
			$this->evaluator->validate($expression);
		}
		foreach ($editable as $name => $source) {
			$expression = $rules[$name] ?? [];
			if ($source === 'code') $config['criteria'][$name] = $expression;
			else $config['groups'][$name]['criteria'] = $expression;
		}
		$config['default_group'] = $defaultGroup;
		$this->write($this->settingsGroup, $this->groupSettingsName, $config);
	}

	/**
	 * Creates one host-managed BASE3 group, not a native group or role.
	 * @param string $name Unique lowercase technical name
	 * @param string $description Human-readable description
	 * @return void
	 * @throws InvalidArgumentException For invalid or duplicate names
	 * @sideeffects Persists the project-managed BASE3 group
	 */
	public function createGroup(string $name, string $description): void {
		$name = trim($name);
		$description = trim($description);
		if (!$this->validGroupName($name) || $description === '' || mb_strlen($description) > 250) {
			throw new InvalidArgumentException('Invalid BASE3 group name or description.');
		}
		foreach ($this->getGroupEntries() as $entry) {
			if ((string)$entry['group']->name === $name) {
				throw new InvalidArgumentException('BASE3 group already exists.');
			}
		}
		$config = $this->groupSettings();
		$config['groups'][$name] = ['description' => $description, 'criteria' => []];
		$this->write($this->settingsGroup, $this->groupSettingsName, $config);
	}

	/**
	 * Removes only unreferenced, host-managed BASE3 groups.
	 * @param string $name Managed logical group name
	 * @return void
	 * @throws InvalidArgumentException When locked, missing, fallback or referenced by a feature
	 * @sideeffects Removes a managed group from host settings
	 */
	public function removeGroup(string $name): void {
		$config = $this->groupSettings();
		if (!isset($config['groups'][$name]) || $name === $this->getDefaultGroup() || $this->referencesGroup($name)) {
			throw new InvalidArgumentException('Group is locked, missing, or referenced.');
		}
		unset($config['groups'][$name]);
		$this->write($this->settingsGroup, $this->groupSettingsName, $config);
	}

	/**
	 * Discovers features from the current host plugin class map; never fabricates feature definitions.
	 * @return array<string,IFeature> Discovered features keyed by stable getName()
	 * @throws InvalidArgumentException On duplicate feature names
	 */
	public function getFeatures(): array {
		$features = [];
		foreach ($this->classMap->getInstancesByInterface(IFeature::class) as $feature) {
			if (!$feature instanceof IFeature) {
				continue;
			}
			$name = $feature::getName();
			if (isset($features[$name])) {
				throw new InvalidArgumentException('Duplicate BASE3 feature name.');
			}
			$features[$name] = $feature;
		}
		ksort($features);
		return $features;
	}

	/**
	 * Returns the currently persisted feature audience overrides, excluding feature defaults.
	 * The returned values retain explicit empty audiences and are not automatically expanded.
	 * @return array<string,array<string,mixed>> Saved overrides keyed by feature name
	 */
	public function getFeatureOverrides(): array {
		return $this->featureSettings()['rules'] ?? [];
	}

	/**
	 * Returns a discovered feature's overridden audience, or its declared default audience.
	 * @param IFeature $feature Feature declared by the owning BASE3 runtime
	 * @return array<string,mixed> Complete audience expression
	 */
	public function getFeatureAudience(IFeature $feature): array {
		$rules = $this->featureSettings()['rules'] ?? [];
		$name = $feature::getName();
		return array_key_exists($name, $rules) ? $rules[$name] : $feature->getDefaultAudience();
	}

	/**
	 * Validates and replaces all discovered feature audience overrides in one host settings write.
	 * @param array<string,array> $rules Features keyed by discovered names
	 * @return void
	 * @throws InvalidArgumentException On invalid rule or unknown feature/group
	 * @sideeffects Replaces the project-managed feature audience settings dataset
	 */
	public function replaceFeatures(array $rules): void {
		$features = $this->getFeatures();
		$groups = array_map(static fn(array $entry): string => (string)$entry['group']->name, $this->getGroupEntries());
		foreach ($rules as $name => $expression) {
			if (!is_string($name) || !isset($features[$name]) || !is_array($expression)) {
				throw new InvalidArgumentException('Unknown feature audience.');
			}
			$this->evaluator->validate($expression, $groups);
		}
		$this->write($this->featureSettingsGroup ?? $this->settingsGroup, $this->featureSettingsName, ['rules' => $rules]);
	}

	/**
	 * @param string $name Exact logical group name
	 * @return bool Whether a discovered feature's effective audience references the group
	 * @throws \Throwable On invalid or unavailable catalog data
	 */
	public function referencesGroup(string $name): bool {
		foreach ($this->getFeatures() as $feature) {
			if ($this->containsGroup($this->getFeatureAudience($feature), $name)) {
				return true;
			}
		}
		return false;
	}

	/* Private methods */

	private function effectiveGroups(?User $user, array $entries): array {
		$groups = [];
		$editableMatched = false;

		foreach ($entries as $entry) {
			if (!$this->evaluator->matches($user, $entry['criteria'])) {
				continue;
			}
			$groups[(string)$entry['group']->name] = $entry['group'];
			if ($entry['editable']) {
				$editableMatched = true;
			}
		}

		if ($user !== null && !$editableMatched) {
			$default = $this->getDefaultGroup();
			foreach ($entries as $entry) {
				if ((string)$entry['group']->name === $default && $this->defaultGroupEligible($entry)) {
					$groups[$default] = $entry['group'];
					break;
				}
			}
		}

		return array_values($groups);
	}

	private function defaultGroupEligible(array $entry): bool {
		return $entry['editable']
			&& in_array($entry['source'], $this->defaultGroupSources, true)
			&& !in_array((string)$entry['group']->name, ['development', 'administration'], true);
	}

	private function containsGroup(array $expression, string $name): bool {
		if (array_key_exists('group', $expression)) {
			return $expression['group'] === $name;
		}
		foreach (['any', 'all'] as $operator) {
			foreach (($expression[$operator] ?? []) as $item) {
				if (is_array($item) && $this->containsGroup($item, $name)) {
					return true;
				}
			}
		}
		return isset($expression['not']) && is_array($expression['not']) && $this->containsGroup($expression['not'], $name);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function groupSettings(): array {
		$config = $this->settings->get($this->settingsGroup, $this->groupSettingsName, []);
		if (array_key_exists('assignments', $config)) {
			throw new \RuntimeException('Group settings require the versioned BASE3 criteria migration.');
		}
		if (!is_array($config['groups'] ?? []) || !is_array($config['criteria'] ?? []) || !is_string($config['default_group'] ?? '')) {
			throw new InvalidArgumentException('Malformed BASE3 group settings.');
		}
		return $config;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function featureSettings(): array {
		$config = $this->settings->get($this->featureSettingsGroup ?? $this->settingsGroup, $this->featureSettingsName, []);
		if (array_key_exists('grants', $config)) {
			throw new \RuntimeException('Feature settings require the versioned BASE3 audience migration.');
		}
		$rules = $config['rules'] ?? [];
		if (!is_array($rules) || (array_is_list($rules) && $rules !== [])) {
			throw new InvalidArgumentException('Invalid feature audience settings.');
		}
		foreach ($rules as $name => $expression) {
			if (!is_string($name) || !is_array($expression)) {
				throw new InvalidArgumentException('Invalid saved feature rule.');
			}
		}
		return $config;
	}

	/**
	 * @return array<string,IGroup>
	 */
	private function codeGroups(): array {
		$definitions = [];
		foreach ($this->classMap->getInstancesByInterface(IGroup::class) as $definition) {
			if (!$definition instanceof IGroup) {
				continue;
			}
			$name = (string)$definition->getGroup()->name;
			if (!$this->validGroupName($name) || isset($definitions[$name])) {
				throw new InvalidArgumentException('Duplicate or invalid code-owned group.');
			}
			$definitions[$name] = $definition;
		}
		return $definitions;
	}

	private function validGroupName(string $name): bool {
		return (bool)preg_match('/^[a-z][a-z0-9_-]{1,63}$/D', $name);
	}

	private function write(string $group, string $name, array $settings): void {
		$this->settings->set($group, $name, $settings);
		$this->settings->save();
	}
}
