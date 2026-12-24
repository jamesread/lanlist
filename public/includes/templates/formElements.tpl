
<div>
{foreach from = $elements item = "element"}
	{if is_array($element)}
		{include file = "formElements.tpl" elements=$element}
	{else}
		{if $element->getType() eq 'ElementHidden'}
			<input type = "hidden" name = "{$element->getName()}" value = "{$element->getValue()}" />
		{elseif $element->getType() eq 'ElementHtml'}
			{* Read-only fields (addElementReadOnly) have a caption and hold data: escaped. Captionless ones are messages written as HTML. *}
			{if $element->getCaption() ne '' && $element->getValue() !== '<em>not set</em>'}{$element->getValue()}{else}{$element->getValue() nofilter}{/if}
		{elseif $element->getType() eq 'ElementButton'}
			<button value = "{$form->getName()}" name = "{$element->getName()}" type = "submit">{$element->getCaption()}</button>
		{else}
			<fieldset>
				<label class = "{($element->isRequired()) ? 'required' : 'optional'}" for = "{$element->getName()}">{$element->getCaption()}</label>

				{$element|render_element nofilter}

				{if $element->description ne ''}
				<p class = "description"><img src = "resources/images/icons/help.png" class = "imageIcon" alt = "Form element help" />{$element->description nofilter}</p>
				{/if}

				<datalist id = "suggestedValues_{$element->getName()}">
				{foreach from = $element->getSuggestedValues() key = sv item = caption}
					<option value = "{$sv}">{$caption}</option>
				{/foreach}
				</datalist>

				{if $element->getValidationError() ne ''}
				<p class = "formValidationError">{$element->getValidationError()}</p>
				{/if}
			</fieldset>
		{/if}
	{/if}
{/foreach}

</div>
