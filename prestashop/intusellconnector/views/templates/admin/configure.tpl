{*
 * inTusell Connector — configuration screen.
 *
 * Every visible string arrives pre-translated in `intusell_labels`
 * (see Intusellconnector::getLabels). Smarty keys module translations by
 * TEMPLATE name, so translating here as well would split one screen across
 * two catalogue namespaces.
 *}
<div class="panel">
	<div class="panel-heading">
		<i class="icon-plug"></i> {$intusell_labels.heading|escape:'html':'UTF-8'}
	</div>

	<p>{$intusell_labels.intro|escape:'html':'UTF-8'}</p>

	<table class="table" style="max-width:720px">
		<tbody>
			<tr>
				<th style="width:220px">{$intusell_labels.webservice|escape:'html':'UTF-8'}</th>
				<td>
					{if $intusell_webservice_enabled}
						<span class="badge badge-success">{$intusell_labels.webservice_on|escape:'html':'UTF-8'}</span>
					{else}
						<span class="badge badge-danger">{$intusell_labels.webservice_off|escape:'html':'UTF-8'}</span>
					{/if}
				</td>
			</tr>
			<tr>
				<th>{$intusell_labels.key|escape:'html':'UTF-8'}</th>
				<td>
					{if $intusell_has_key}
						<code>{$intusell_key_masked|escape:'html':'UTF-8'}</code>
					{else}
						<span class="badge badge-danger">{$intusell_labels.key_missing|escape:'html':'UTF-8'}</span>
					{/if}
				</td>
			</tr>
			<tr>
				<th>{$intusell_labels.permissions|escape:'html':'UTF-8'}</th>
				<td>{$intusell_permission_count|intval} / {$intusell_expected_permission_count|intval}</td>
			</tr>
			<tr>
				<th>{$intusell_labels.store_url|escape:'html':'UTF-8'}</th>
				<td><code>{$intusell_store_url|escape:'html':'UTF-8'}</code></td>
			</tr>
			<tr>
				<th>{$intusell_labels.checkout|escape:'html':'UTF-8'}</th>
				<td>
					{if $intusell_checkout_enabled}
						<span class="badge badge-success">{$intusell_labels.checkout_on|escape:'html':'UTF-8'}</span>
					{else}
						<span class="badge badge-warning">{$intusell_labels.checkout_off|escape:'html':'UTF-8'}</span>
					{/if}
					<p class="help-block">{$intusell_labels.checkout_hint|escape:'html':'UTF-8'}</p>
				</td>
			</tr>
			{* Order status notifications — v1.8.0. Two facts, not one:
			   "registered" answers "will it ever fire", "last notification"
			   answers "did it actually get through". *}
			<tr>
				<th>{$intusell_labels.order_status|escape:'html':'UTF-8'}</th>
				<td>
					{if $intusell_order_status_hook}
						<span class="badge badge-success">{$intusell_labels.order_status_on|escape:'html':'UTF-8'}</span>
					{else}
						<span class="badge badge-danger">{$intusell_labels.order_status_off|escape:'html':'UTF-8'}</span>
					{/if}
					<span style="margin-left:8px">
						{$intusell_labels.order_status_hook|escape:'html':'UTF-8'}:
						{if $intusell_order_status_hook}{$intusell_labels.order_status_yes|escape:'html':'UTF-8'}{else}{$intusell_labels.order_status_no|escape:'html':'UTF-8'}{/if}
					</span>
					<span style="margin-left:8px">
						{$intusell_labels.order_status_last|escape:'html':'UTF-8'}:
						{if $intusell_order_status_last_at}
							<code>{$intusell_order_status_last_at|escape:'html':'UTF-8'}</code>
							{if $intusell_order_status_last_code}(HTTP {$intusell_order_status_last_code|intval}){/if}
						{else}
							{$intusell_labels.order_status_never|escape:'html':'UTF-8'}
						{/if}
					</span>
					<p class="help-block">{$intusell_labels.order_status_hint|escape:'html':'UTF-8'}</p>
					{if !$intusell_order_status_hook}
						<p class="help-block"><strong>{$intusell_labels.order_status_hook_missing|escape:'html':'UTF-8'}</strong></p>
					{/if}
				</td>
			</tr>
			<tr>
				<th>{$intusell_labels.version|escape:'html':'UTF-8'}</th>
				<td>{$intusell_module_version|escape:'html':'UTF-8'}</td>
			</tr>
		</tbody>
	</table>

	{if !$intusell_ready}
		<div class="alert alert-warning">{$intusell_labels.not_ready|escape:'html':'UTF-8'}</div>
	{/if}

	{* Firewall / CDN note — v1.7.0. Static text: the module makes no
	   HTTP call of its own to detect a firewall. *}
	<div class="alert alert-info">
		<strong>{$intusell_labels.firewall|escape:'html':'UTF-8'}</strong>
		<p style="margin-top:6px">{$intusell_labels.firewall_hint|escape:'html':'UTF-8'}</p>
	</div>

	<form method="post" action="{$intusell_form_action|escape:'html':'UTF-8'}">
		<button type="submit" name="submitIntusellConnect" class="btn btn-primary btn-lg"{if !$intusell_ready} disabled="disabled"{/if}>
			<i class="icon-external-link"></i> {$intusell_labels.connect|escape:'html':'UTF-8'}
		</button>
		<p class="help-block">{$intusell_labels.connect_hint|escape:'html':'UTF-8'}</p>
	</form>

	<hr />

	<form method="post" action="{$intusell_form_action|escape:'html':'UTF-8'}">
		<button type="submit" name="submitIntusellReconfigure" class="btn btn-default">
			<i class="icon-refresh"></i> {$intusell_labels.reconfigure|escape:'html':'UTF-8'}
		</button>
		<span class="help-block" style="display:inline-block;margin-left:8px">{$intusell_labels.reconfigure_hint|escape:'html':'UTF-8'}</span>
	</form>

	<form method="post" action="{$intusell_form_action|escape:'html':'UTF-8'}">
		<button type="submit" name="submitIntusellCheckoutToggle" class="btn btn-default">
			<i class="icon-shopping-cart"></i>
			{if $intusell_checkout_enabled}{$intusell_labels.checkout_turn_off|escape:'html':'UTF-8'}{else}{$intusell_labels.checkout_turn_on|escape:'html':'UTF-8'}{/if}
		</button>
		<span class="help-block" style="display:inline-block;margin-left:8px">{$intusell_labels.checkout_hint|escape:'html':'UTF-8'}</span>
	</form>

	<form method="post" action="{$intusell_form_action|escape:'html':'UTF-8'}">
		<button type="submit" name="submitIntusellRegenerate" class="btn btn-default">
			<i class="icon-key"></i> {$intusell_labels.regenerate|escape:'html':'UTF-8'}
		</button>
		<span class="help-block" style="display:inline-block;margin-left:8px">{$intusell_labels.regenerate_hint|escape:'html':'UTF-8'}</span>
	</form>
</div>

{* Test installations only — collapsed so nobody changes it by accident. *}
<div class="panel">
	<div class="panel-heading">
		<i class="icon-cogs"></i> {$intusell_labels.advanced|escape:'html':'UTF-8'}
	</div>
	<form method="post" action="{$intusell_form_action|escape:'html':'UTF-8'}" class="form-horizontal">
		<div class="form-group">
			<label class="control-label col-lg-3">{$intusell_labels.base_url|escape:'html':'UTF-8'}</label>
			<div class="col-lg-6">
				<input type="text" name="intusell_base_url" value="{$intusell_base_url|escape:'html':'UTF-8'}" class="form-control" />
				<p class="help-block">{$intusell_labels.base_url_hint|escape:'html':'UTF-8'}</p>
			</div>
			<div class="col-lg-3">
				<button type="submit" name="submitIntusellBaseUrl" class="btn btn-default">
					{$intusell_labels.save|escape:'html':'UTF-8'}
				</button>
			</div>
		</div>
	</form>
</div>
