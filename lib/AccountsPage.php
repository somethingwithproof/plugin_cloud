<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_cloud, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_cloud
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

namespace Somethingwithproof\Cloud;

/**
 * The Cloud Accounts page. Every provider or user string is escaped where
 * it is printed; no stored credential is ever printed, only whether one is
 * stored (REQ-CRED-004). Every action that changes state is a POST form, and
 * csrf-magic adds its token to each.
 */
final class AccountsPage {
	/**
	 * Entry-point filename for Cloud Accounts actions and links.
	 */
	public const FILE = 'cloud_accounts.php';

	/**
	 * Build the Cloud Accounts page presenter.
	 *
	 * @param AccountRepository $accounts    cloud account repository
	 * @param CredentialStore   $credentials encrypted credential store
	 * @param DeviceRepository  $devices     scope device repository
	 */
	public function __construct(
		private readonly AccountRepository $accounts,
		private readonly CredentialStore $credentials,
		private readonly DeviceRepository $devices,
	) {
	}

	/**
	 * Render the Cloud Accounts table with verification and delete actions.
	 *
	 * @return void
	 */
	public function renderList(): void {
		html_start_box(__('Cloud Accounts', 'cloud'), '100%', '', '3', 'center', self::FILE . '?action=edit');

		print '<tr class="tableHeader"><th>' . implode('</th><th>', array_map('html_escape', [
			__('Name', 'cloud'),
			__('Provider', 'cloud'),
			__('Credential', 'cloud'),
			__('State', 'cloud'),
			__('Verify', 'cloud'),
			__('Device', 'cloud'),
			__('Actions', 'cloud'),
		])) . '</th></tr>';

		$accounts = $this->accounts->all();

		if ($accounts === []) {
			print '<tr><td colspan="7"><em>' . html_escape(__('No cloud accounts yet.', 'cloud')) . '</em></td></tr>';
		}

		foreach ($accounts as $account) {
			print '<tr class="tableRow">'
				. '<td><a class="linkEditMain" href="' . html_escape(self::FILE . '?action=edit&id=' . $account->id) . '">'
					. html_escape($account->name) . '</a></td>'
				. '<td>' . html_escape($account->provider->label()) . '</td>'
				. '<td>' . html_escape($this->credentialSummary($account)) . '</td>'
				. '<td>' . html_escape($account->enabled() ? __('Enabled', 'cloud') : __('Disabled', 'cloud')) . '</td>'
				. '<td title="' . html_escape($account->verifyStatus->message()) . '">'
					. html_escape($account->verifyStatus->message()) . '</td>'
				. '<td>' . $this->deviceCell($account) . '</td>'
				. '<td>' . $this->actionForm($account->id, 'verify', __('Verify', 'cloud')) . ' '
					. $this->actionForm($account->id, 'delete', __('Delete', 'cloud')) . '</td>'
				. '</tr>';
		}

		html_end_box();
	}

	/**
	 * @param array<string, mixed>  $input  the rejected form values, to show again
	 * @param array<string, string> $errors field => message
	 */
	public function renderEdit(?Account $account, array $input = [], array $errors = []): void {
		$value = static function (string $field, string $current) use ($input): string {
			return array_key_exists($field, $input) ? Row::string($input, $field) : $current;
		};

		$provider = Provider::tryFrom($value('provider', $account?->provider->value ?? Provider::DigitalOcean->value))
			?? Provider::DigitalOcean;
		$offered  = $account === null ? Provider::released() : [$account->provider];

		print '<form method="post" action="' . html_escape(self::FILE) . '">';
		html_start_box(
			$account === null ? __('New Cloud Account', 'cloud') : __('Cloud Account: %s', html_escape($account->name), 'cloud'),
			'100%',
			'',
			'3',
			'center',
			''
		);

		foreach ($errors as $message) {
			print '<tr><td colspan="2" class="textError">' . html_escape($message) . '</td></tr>';
		}

		$this->select(
			'provider',
			__('Provider', 'cloud'),
			array_combine(
				array_map(static fn (Provider $p): string => $p->value, $offered),
				array_map(static fn (Provider $p): string => $p->label(), $offered)
			),
			$provider->value
		);
		$this->text('name', __('Name', 'cloud'), $value('name', $account->name ?? ''), 100);
		$this->renderPollerSelect($account, $input);

		foreach ($provider->scopeFields() as $field => $rule) {
			$this->text(
				'scope_' . $field,
				AccountInput::scopeLabel($field),
				$value('scope_' . $field, $account?->scope[$field] ?? ''),
				512
			);
		}

		$sources = $provider->credentialSources();
		$this->select(
			'credential_source',
			__('Credential Source', 'cloud'),
			array_combine(
				array_map(static fn (CredentialSource $s): string => $s->value, $sources),
				array_map(static fn (CredentialSource $s): string => $s->label(), $sources)
			),
			$value('credential_source', $account?->credentialSource->value ?? CredentialSource::Vault->value)
		);
		$this->text(
			'credential_file',
			__('Credential File', 'cloud'),
			$value('credential_file', $account->credentialFile ?? ''),
			512
		);

		// The credential is write-only: the box is always empty, and leaving it
		// empty keeps the stored value.
		print '<tr><td>' . html_escape(__('Credential', 'cloud')) . '<br><small>' . html_escape(
			$account !== null && $this->credentials->hasVaultCredential($account->id)
				? __('A credential is stored. Leave blank to keep it.', 'cloud')
				: __('Paste the token or key to store in the vault.', 'cloud')
		) . '</small></td>'
			. '<td><textarea name="credential" rows="4" cols="60" autocomplete="off" spellcheck="false"></textarea></td></tr>';

		$this->text(
			'collect_interval',
			__('Collection Interval', 'cloud'),
			$value('collect_interval', (string) ($account->collectInterval ?? AccountInput::DEFAULT_COLLECT)),
			5
		);
		$this->text(
			'discover_interval',
			__('Discovery Interval', 'cloud'),
			$value('discover_interval', (string) ($account->discoverInterval ?? AccountInput::DEFAULT_DISCOVER)),
			5
		);
		$this->text(
			'request_share',
			__('Request Share', 'cloud'),
			$value('request_share', (string) ($account->requestShare ?? AccountInput::DEFAULT_SHARE)),
			3
		);
		$this->text(
			'monthly_ceiling',
			__('Monthly Ceiling', 'cloud'),
			$value('monthly_ceiling', $account?->monthlyCeiling === null ? '' : (string) $account->monthlyCeiling),
			12
		);

		$enabled = array_key_exists('enabled', $input) ? Row::bool($input, 'enabled') : ($account?->enabled() ?? true);
		print '<tr><td>' . html_escape(__('Enabled', 'cloud')) . '</td><td><input type="checkbox" name="enabled" value="on"'
			. ($enabled ? ' checked' : '') . '></td></tr>';

		html_end_box();

		print '<input type="hidden" name="action" value="save">'
			. '<input type="hidden" name="id" value="' . ($account->id ?? 0) . '">'
			. '<input type="submit" class="ui-button" value="' . html_escape(__('Save', 'cloud')) . '">'
			. '</form>';
	}

	/**
	 * The step before a delete: the account's name, what deleting removes,
	 * and a form that repeats the delete with confirm=1.
	 */
	public function renderDeleteConfirm(Account $account): void {
		html_start_box(__('Delete', 'cloud'), '100%', '', '3', 'center', '');

		print '<tr><td>' . html_escape(__(
			'Delete %s? This removes the account, its stored credential, series mappings, resources and observations, and cannot be undone. Its Cacti devices and graphs are left in place.',
			$account->name,
			'cloud'
		)) . '</td></tr>';

		print '<tr><td><form method="post" action="' . html_escape(self::FILE) . '" style="display:inline">'
			. '<input type="hidden" name="action" value="delete">'
			. '<input type="hidden" name="id" value="' . $account->id . '">'
			. '<input type="hidden" name="confirm" value="1">'
			. '<input type="submit" class="ui-button" value="' . html_escape(__('Delete', 'cloud')) . '">'
			. '</form> <a class="ui-button" href="' . html_escape(self::FILE) . '">' . html_escape(__('Cancel', 'cloud')) . '</a></td></tr>';

		html_end_box();
	}

	/**
	 * Summarize the account's credential storage state without revealing secrets.
	 *
	 * @param Account $account target cloud account
	 * @return string translated credential status label
	 */
	private function credentialSummary(Account $account): string {
		return match ($account->credentialSource) {
			CredentialSource::Vault    => $this->credentials->hasVaultCredential($account->id)
				? __('Stored in the vault', 'cloud')
				: __('None stored', 'cloud'),
			CredentialSource::File     => __('File on the poller', 'cloud'),
			CredentialSource::Instance => __('Instance identity', 'cloud'),
		};
	}

	/**
	 * A link to the account's scope device, or the button that creates it.
	 */
	private function deviceCell(Account $account): string {
		$host = $this->devices->hostFor($account->id);

		if ($host !== null) {
			return '<a class="linkEditMain" href="' . html_escape('../../host.php?action=edit&id=' . $host) . '">'
				. html_escape(__('Device %d', $host, 'cloud')) . '</a>';
		}

		return $this->actionForm($account->id, 'create_device', __('Create Cacti Device', 'cloud'));
	}

	/**
	 * Build an inline POST form button for a single account action.
	 *
	 * @param int    $id     account ID
	 * @param string $action POST action identifier
	 * @param string $label  escaped button label
	 * @return string HTML form markup
	 */
	private function actionForm(int $id, string $action, string $label): string {
		return '<form method="post" action="' . html_escape(self::FILE) . '" style="display:inline">'
			. '<input type="hidden" name="action" value="' . html_escape($action) . '">'
			. '<input type="hidden" name="id" value="' . $id . '">'
			. '<input type="submit" class="ui-button" value="' . html_escape($label) . '">'
			. '</form>';
	}

	/**
	 * Print a labeled text input table row.
	 *
	 * @param string $name   input field name and id
	 * @param string $label  visible field label
	 * @param string $value  current field value
	 * @param int    $length maximum input character length
	 * @return void
	 */
	private function text(string $name, string $label, string $value, int $length): void {
		print '<tr><td><label for="' . html_escape($name) . '">' . html_escape($label) . '</label></td>'
			. '<td><input type="text" id="' . html_escape($name) . '" name="' . html_escape($name) . '" value="'
				. html_escape($value) . '" maxlength="' . $length . '" size="' . min(60, $length) . '"></td></tr>';
	}

	/**
	 * Render an enabled-poller selector that preserves the current poller when
	 * enabled and requires an explicit replacement when the current poller is
	 * disabled or unavailable.
	 *
	 * @param ?Account             $account existing account, or null when creating
	 * @param array<string, mixed> $input   rejected form input values, if any
	 * @return void
	 */
	private function renderPollerSelect(?Account $account, array $input): void {
		$pollers    = $this->accounts->enabledPollers();
		$rawCurrent = array_key_exists('poller_id', $input)
			? Row::string($input, 'poller_id')
			: (string) ($account->pollerId ?? Account::MAIN_POLLER);
		$currentId  = ctype_digit($rawCurrent) ? (int) $rawCurrent : 0;

		if ($pollers === null) {
			$this->select(
				'poller_id',
				'Poller',
				['' => 'Unable to load enabled pollers; retry later'],
				''
			);

			return;
		}

		$options  = [];
		$selected = '';

		if ($currentId > 0 && isset($pollers[$currentId])) {
			$selected = (string) $currentId;
		} else {
			$options[''] = $account !== null && !isset($pollers[$account->pollerId])
				? sprintf('Select an enabled poller (current poller %d is disabled)', $account->pollerId)
				: 'Select an enabled poller';
		}

		foreach ($pollers as $id => $name) {
			$options[(string) $id] = sprintf('%s (#%d)', $name, $id);
		}

		$this->select('poller_id', 'Poller', $options, $selected);
	}

	/**
	 * @param array<int|string, string> $options
	 */
	private function select(string $name, string $label, array $options, string $current): void {
		print '<tr><td><label for="' . html_escape($name) . '">' . html_escape($label) . '</label></td><td><select id="'
			. html_escape($name) . '" name="' . html_escape($name) . '">';

		foreach ($options as $value => $text) {
			$val = (string) $value;
			print '<option value="' . html_escape($val) . '"' . ($val === $current ? ' selected' : '') . '>'
				. html_escape($text) . '</option>';
		}

		print '</select></td></tr>';
	}
}
