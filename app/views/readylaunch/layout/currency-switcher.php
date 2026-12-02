<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

$enabled = MeprCurrencyService::get_enabled_currencies();
if (count($enabled) < 2) {
    return;
}

if (!MeprCurrencyService::should_show_currency_switcher()) {
    return;
}

$active         = MeprCurrencyService::get_active_currency();
$currency_names = [
    'USD' => 'US Dollar',
    'EUR' => 'Euro',
    'GBP' => 'British Pound',
    'JPY' => 'Japanese Yen',
    'CAD' => 'Canadian Dollar',
    'AUD' => 'Australian Dollar',
    'CHF' => 'Swiss Franc',
    'SEK' => 'Swedish Krona',
    'NOK' => 'Norwegian Krone',
    'DKK' => 'Danish Krone',
    'PLN' => 'Polish Zloty',
    'CZK' => 'Czech Koruna',
    'HUF' => 'Hungarian Forint',
    'BRL' => 'Brazilian Real',
    'MXN' => 'Mexican Peso',
    'INR' => 'Indian Rupee',
    'CNY' => 'Chinese Yuan',
    'KRW' => 'South Korean Won',
    'SGD' => 'Singapore Dollar',
    'HKD' => 'Hong Kong Dollar',
    'NZD' => 'New Zealand Dollar',
    'ZAR' => 'South African Rand',
    'TRY' => 'Turkish Lira',
];
$currency_flags = [
    'USD' => "\u{1F1FA}\u{1F1F8}",
    'EUR' => "\u{1F1EA}\u{1F1FA}",
    'GBP' => "\u{1F1EC}\u{1F1E7}",
    'JPY' => "\u{1F1EF}\u{1F1F5}",
    'CAD' => "\u{1F1E8}\u{1F1E6}",
    'AUD' => "\u{1F1E6}\u{1F1FA}",
    'CHF' => "\u{1F1E8}\u{1F1ED}",
    'SEK' => "\u{1F1F8}\u{1F1EA}",
    'NOK' => "\u{1F1F3}\u{1F1F4}",
    'DKK' => "\u{1F1E9}\u{1F1F0}",
    'PLN' => "\u{1F1F5}\u{1F1F1}",
    'CZK' => "\u{1F1E8}\u{1F1FF}",
    'HUF' => "\u{1F1ED}\u{1F1FA}",
    'BRL' => "\u{1F1E7}\u{1F1F7}",
    'MXN' => "\u{1F1F2}\u{1F1FD}",
    'INR' => "\u{1F1EE}\u{1F1F3}",
    'CNY' => "\u{1F1E8}\u{1F1F3}",
    'KRW' => "\u{1F1F0}\u{1F1F7}",
    'SGD' => "\u{1F1F8}\u{1F1EC}",
    'HKD' => "\u{1F1ED}\u{1F1F0}",
    'NZD' => "\u{1F1F3}\u{1F1FF}",
    'ZAR' => "\u{1F1FF}\u{1F1E6}",
    'TRY' => "\u{1F1F9}\u{1F1F7}",
];

// Build current URL with currency param for each option.
$current_url = remove_query_arg('mepr_set_currency');
?>
<div class="mepr-currency-switcher">
  <label for="mepr-currency-select" class="mepr-currency-switcher__trigger">
    <span class="mepr-currency-switcher__symbol"><?php echo esc_html(MeprCurrencyService::get_symbol($active)); ?></span>
    <span><?php echo esc_html($active); ?></span>
    <svg width="10" height="6" viewBox="0 0 10 6" fill="none"><path d="M1 1L5 5L9 1" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
  </label>
  <select id="mepr-currency-select" class="mepr-currency-switcher__select" onchange="window.location.href=this.value;">
    <?php foreach ($enabled as $code) :
        $switch_url = add_query_arg('mepr_set_currency', $code, $current_url);
        ?>
      <option value="<?php echo esc_url($switch_url); ?>" <?php selected($code, $active); ?>>
        <?php echo esc_html($code . ' - ' . ($currency_names[$code] ?? $code)); ?>
      </option>
    <?php endforeach; ?>
  </select>
</div>
