{*
 * inTusell Connector — the ready-cart link could not be honoured (v1.3.0).
 *
 * Shown when the signed link is expired, malformed, or the merchant switched
 * ready-cart links off. Every visible string arrives pre-translated from
 * Intusellconnector::getFrontLabels — the same reason as the admin template:
 * Smarty keys module translations by TEMPLATE name, so translating here too
 * would split one screen across two catalogue namespaces.
 *
 * `page.tpl` is the theme's own page shell. If a theme does not define the
 * `page_content` block the page still renders, just without this body — which
 * is a degraded page, never a broken one.
 *}
{extends file='page.tpl'}

{block name='page_title'}
	{$intusell_checkout_title|escape:'html':'UTF-8'}
{/block}

{block name='page_content'}
	<p>{$intusell_checkout_message|escape:'html':'UTF-8'}</p>
	<p>
		<a class="btn btn-primary" href="{$intusell_checkout_home|escape:'html':'UTF-8'}">
			{$intusell_checkout_home_label|escape:'html':'UTF-8'}
		</a>
	</p>
{/block}
