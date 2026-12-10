<div class="simpay-wrapper simpay-blik-wrapper" data-payment-type="blik">
  {if $blik_type == 'widget'}
    <form
      action="{$simpay_blik_widget_action|escape:'htmlall':'UTF-8'}"
      method="post"
      class="simpay-blik-form"
      data-simpay-blik-form
      data-simpay-blik-action="{$simpay_blik_widget_action|escape:'htmlall':'UTF-8'}"
      data-simpay-oneclick-enabled="{if isset($simpay_blik_oneclick_enabled) && $simpay_blik_oneclick_enabled}1{else}0{/if}"
      data-simpay-msg-empty="{l s='Enter the BLIK code' d='Modules.Simpay.Shop'}"
      data-simpay-msg-invalid="{l s='Invalid BLIK code' d='Modules.Simpay.Shop'}"
      data-simpay-msg-failed="{l s='BLIK payment failed. Try again.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-loading="{l s='Processing your data, please wait.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-confirm="{l s='Confirm the payment in your banking app.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-wait="{l s='Waiting for confirmation in your banking app…' d='Modules.Simpay.Shop'}"
      data-simpay-msg-rejected="{l s='Payment rejected. Please enter a new BLIK code.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-expired="{l s='BLIK code expired. Please enter a new code.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-success="{l s='Payment confirmed. Redirecting to order confirmation…' d='Modules.Simpay.Shop'}"
      data-simpay-msg-terms="{l s='Please accept the terms before continuing.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-oneclick-wait="{l s='Confirm the payment in your banking app.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-oneclick-info="{l s='You no longer need to enter the BLIK code. You have connected your account %app_label% to this shop during one of your previous payments. You can deactivate this connection in your banking app at any time. We care about your security - purchases still need to be confirmed in the banking app.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-oneclick-info-nolabel="{l s='You no longer need to enter the BLIK code. You have connected your banking app account to this shop during one of your previous payments. You can deactivate this connection in your banking app at any time. We care about your security - purchases still need to be confirmed in the banking app.' d='Modules.Simpay.Shop'}"
      data-simpay-msg-hint="{l s='You can find the BLIK code in your banking app.' d='Modules.Simpay.Shop'}"
    >
      <input type="hidden" name="simpay" value="1">
      <input type="hidden" name="token" value="{$simpay_blik_widget_token|escape:'htmlall':'UTF-8'}">
      <input type="hidden" name="cart_id" value="{$simpay_blik_widget_cart_id|escape:'htmlall':'UTF-8'}">
      <input type="hidden" name="simpay_method_choice" value="blik">

      <div class="simpay-blik-widget">
        <div class="simpay-blik-widget__header">
          <span class="simpay-blik-widget__title">{l s='Pay with BLIK' d='Modules.Simpay.Shop'}</span>
          <img class="simpay-blik-widget__logo" src="{$simpay_blik_widget_assets|escape:'htmlall':'UTF-8'}views/img/option/simpay.svg" alt="SimPay" width="70" height="18">
        </div>

        {* Shown when the customer saved the shop in a banking app: "BLIK without code" first, then "BLIK with code" *}
        <div class="simpay-blik-modes" data-simpay-modes style="display:none;">
          <label class="simpay-blik-mode">
            <input type="radio" class="simpay-blik-mode__radio" name="simpay_blik_mode" value="oneclick" data-simpay-mode-oneclick>
            <span class="simpay-blik-mode__text">
              <span class="simpay-blik-mode__title">{l s='BLIK without code' d='Modules.Simpay.Shop'}</span>
              <span class="simpay-blik-mode__app" data-simpay-app-label></span>
            </span>
          </label>

          <div class="simpay-blik-oneclick" data-simpay-oneclick-section style="display:none;">
            <a href="#" class="simpay-blik-oneclick__switch" data-simpay-alias-change style="display:none;">{l s='Change' d='Modules.Simpay.Shop'}</a>
            <div class="simpay-blik-aliases" data-simpay-alias-list role="radiogroup" aria-label="{l s='Banking app' d='Modules.Simpay.Shop'}" style="display:none;"></div>
            <p class="simpay-blik-oneclick__info" data-simpay-oneclick-info></p>
          </div>

          <label class="simpay-blik-mode">
            <input type="radio" class="simpay-blik-mode__radio" name="simpay_blik_mode" value="code" data-simpay-mode-code>
            <span class="simpay-blik-mode__text">
              <span class="simpay-blik-mode__title">{l s='BLIK with code' d='Modules.Simpay.Shop'}</span>
            </span>
          </label>
        </div>

        {* BLIK code input section *}
        <div class="simpay-blik-code-section" data-simpay-code-section>
          <div class="simpay-blik-widget__field">
            <input
              type="text"
              id="simpay_blik_code_{$simpay_blik_widget_cart_id|escape:'htmlall':'UTF-8'}"
              name="blik_code"
              inputmode="numeric"
              autocomplete="off"
              maxlength="7"
              minlength="6"
              class="simpay-blik-widget__input"
              data-simpay-blik-code
            >
            <label class="simpay-blik-widget__label" for="simpay_blik_code_{$simpay_blik_widget_cart_id|escape:'htmlall':'UTF-8'}">{l s='BLIK code' d='Modules.Simpay.Shop'}</label>
          </div>
        </div>

        <div class="simpay-blik-widget__hint" data-simpay-blik-hint data-state="info" role="status" aria-live="polite">
          <span class="simpay-blik-widget__loader" aria-hidden="true" data-simpay-blik-loader></span>
          <span data-simpay-blik-message>{l s='You can find the BLIK code in your banking app.' d='Modules.Simpay.Shop'}</span>
        </div>

        <div class="simpay-blik-widget__actions">
          <div data-simpay-terms-slot></div>
          <div data-simpay-main-button-slot></div>
        </div>
      </div>
    </form>
  {else}
    {l s='You’ll be redirected to the secure payment gateway.' d='Modules.Simpay.Shop'}
  {/if}
</div>
