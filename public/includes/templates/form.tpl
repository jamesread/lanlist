{* Copy of libAllure's form.tpl (templates/ here are searched first): scripts print unescaped, and every form carries the CSRF token (checked by lanlistValidateForm). *}
{assign var = "excludeBox" value = $excludeBox|default:false}

{if $excludeBox eq true}
	{if !empty($form->getTitle)}
		<h3>{$form->getTitle()}</h3>
	{/if}
{else}
<div class = "box">
	<h2>{$form->getTitle()}</h2>
{/if}

	<!-- FORM:{$form->getName()} (rendered by template engine) !-->
	<form enctype = "{$form->getEnctype()}" id = "{$form->getName()}" action = "{$form->getAction()}" method = "post">
		{csrf}
		{if !empty($formError)}<p class = "bad" role = "alert">{$formError}</p>{/if}
		{include file = "formElements.tpl" elements=$elements}

		{if isset($scripts)}
			{foreach from = $scripts item = script}
				<script type = "text/javascript">
				{$script nofilter}
				</script>
			{/foreach}
		{/if}
	</form>

{if not $excludeBox eq true}
</div>
{/if}
