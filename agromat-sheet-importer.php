<?php

/**
 * Plugin Name: Agromat Sheet Importer
 * Description: Imports data from a Google Spreadsheet.
 * Version: 0.2.0
 * Author: Studio Widok
 */

if (!defined('ABSPATH')) exit;

define('AGROMAT_SHEET_IMPORTER_VERSION', '0.2.0');
define('AGROMAT_IMPORT_HOOK', 'agromat_sheet_importer_import');
define('AGROMAT_OPTIONS_KEY', 'agromat_sheet_importer_options');

/*
|--------------------------------------------------------------------------
| Default Options
|--------------------------------------------------------------------------
*/

function agromat_default_options() {
  return [
    'sheet_url'       => '',
    'prices_csv'      => '',
    'prices_csv_old'  => '',
    'frontend_enabled' => 1,
    'import_key'      => wp_generate_password(24, false, false),
  ];
}

function agromat_get_options() {
  $options = get_option(AGROMAT_OPTIONS_KEY);
  if (!$options) {
    $options = agromat_default_options();
    update_option(AGROMAT_OPTIONS_KEY, $options);
  }
  return $options;
}

function agromat_update_options($options) {
  update_option(AGROMAT_OPTIONS_KEY, $options);
}

/*
|--------------------------------------------------------------------------
| CSV Parser
|--------------------------------------------------------------------------
*/

function agromat_parse_csv($csv_string) {
  $rows = [];
  $lines = explode("\n", $csv_string);

  foreach ($lines as $line) {
    $rows[] = str_getcsv($line);
  }

  return $rows;
}

/*
|--------------------------------------------------------------------------
| Import Logic
|--------------------------------------------------------------------------
*/

add_filter(AGROMAT_IMPORT_HOOK, function ($result = []) {
  $options = agromat_get_options();

  if (empty($options['sheet_url'])) {
    return ['status' => 'error', 'message' => 'Missing sheet URL'];
  }

  $response = wp_remote_get($options['sheet_url'], [
    'timeout' => 20,
  ]);

  if (is_wp_error($response)) {
    return ['status' => 'error', 'message' => 'Request failed'];
  }

  if (wp_remote_retrieve_response_code($response) !== 200) {
    return ['status' => 'error', 'message' => 'Non-200 response'];
  }

  $new_csv = wp_remote_retrieve_body($response);

  if (empty($new_csv)) {
    return ['status' => 'error', 'message' => 'Empty CSV'];
  }

  $new_rows = agromat_parse_csv($new_csv);
  $new_rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $new_rows[0][0]);

  if (empty($new_rows[0][0])) {
    return ['status' => 'error', 'message' => 'Missing date in CSV'];
  }

  $new_date = strtotime(trim($new_rows[0][0]));
  if (!$new_date) {
    return ['status' => 'error', 'message' => 'Invalid date format'];
  }

  if (!empty($options['prices_csv'])) {
    $current_rows = agromat_parse_csv($options['prices_csv']);

    if (!empty($current_rows[0][0])) {
      $current_date = strtotime(trim($current_rows[0][0]));

      if ($current_date && $new_date <= $current_date) {
        return [
          'status' => 'skipped',
          'message' => 'Update aborted: new date is not newer than current date',
          'new_date' => date('Y-m-d H:i:s', $new_date),
          'current_date' => date('Y-m-d H:i:s', $current_date),
        ];
      }
    }

    $options['prices_csv_old'] = $options['prices_csv'];
  }

  $options['prices_csv'] = $new_csv;
  agromat_update_options($options);

  return [
    'status' => 'success',
    'message' => 'Import successful',
    'new_date' => date('Y-m-d H:i:s', $new_date),
  ];
});

/*
|--------------------------------------------------------------------------
| Admin Page
|--------------------------------------------------------------------------
*/

add_action('admin_menu', function () {
  add_options_page(
    'Agromat Sheet Importer',
    'Agromat Sheet Importer',
    'manage_options',
    'agromat-sheet-importer',
    'agromat_render_options_page'
  );
});

function agromat_normalize_sheet_url($url) {
  $url = trim($url);

  if (empty($url)) {
    return '';
  }

  // Only process Google Sheets URLs
  if (strpos($url, 'docs.google.com/spreadsheets') === false) {
    return $url;
  }

  // Extract spreadsheet ID
  if (preg_match('#/spreadsheets/d/([a-zA-Z0-9-_]+)#', $url, $matches)) {
    $sheet_id = $matches[1];
  } else {
    return $url;
  }

  // Extract gid if present
  $gid = 0;
  if (preg_match('/[?&]gid=([0-9]+)/', $url, $gid_matches)) {
    $gid = $gid_matches[1];
  }

  return sprintf(
    'https://docs.google.com/spreadsheets/d/%s/export?format=csv&gid=%s',
    $sheet_id,
    $gid
  );
}

function agromat_render_options_page() {
  if (!current_user_can('manage_options')) return;

  $options = agromat_get_options();

  if (isset($_POST['agromat_save'])) {
    check_admin_referer('agromat_save_settings');

    $raw_url = esc_url_raw($_POST['sheet_url']);
    $options['sheet_url'] = agromat_normalize_sheet_url($raw_url);

    $options['frontend_enabled'] = isset($_POST['frontend_enabled']) ? 1 : 0;

    if (isset($_POST['prices_csv']))
      $options['prices_csv'] = wp_unslash($_POST['prices_csv']);

    if (isset($_POST['prices_csv_old']))
      $options['prices_csv_old'] = wp_unslash($_POST['prices_csv_old']);

    agromat_update_options($options);

    echo '<div class="updated"><p>Settings saved.</p></div>';
  }

  $manual_url = admin_url('admin-post.php?action=agromat_import&key=' . $options['import_key']);
?>

  <div class="wrap">
    <h1>Agromat Sheet Importer</h1>

    <form method="post">
      <?php wp_nonce_field('agromat_save_settings'); ?>

      <table class="form-table">
        <tr>
          <th scope="row">Google Sheet CSV URL</th>
          <td>
            <input type="url" name="sheet_url"
              value="<?php echo esc_attr($options['sheet_url']); ?>"
              style="width: 100%;"
              class="regular-text">

            <p class="description">
              Paste a Google Sheet link that is publicly viewable (Anyone with the link → View).
              The sheet does not need to be editable. A normal /edit link is fine.
            </p>
          </td>
        </tr>

        <tr>
          <th scope="row">Enable frontend display</th>
          <td>
            <label>
              <input type="checkbox" name="frontend_enabled"
                <?php checked($options['frontend_enabled'], 1); ?>>
              Enable
            </label>
          </td>
        </tr>
        <tr>

          <th scope="row">Current prices_csv</th>
          <td>
            <textarea name="prices_csv"
              rows="10"
              class="large-text code"><?php echo esc_textarea($options['prices_csv'] ?? ''); ?></textarea>
          </td>
        </tr>

        <tr>
          <th scope="row">Old prices_csv_old</th>
          <td>
            <textarea name="prices_csv_old"
              rows="10"
              class="large-text code"><?php echo esc_textarea($options['prices_csv_old'] ?? ''); ?></textarea>
          </td>
        </tr>

      </table>

      <p>
        <button type="submit" name="agromat_save" class="button button-primary">
          Save Settings
        </button>
      </p>
    </form>

    <hr>

    <h2>Manual Import</h2>
    <p>
      <a href="<?php echo esc_url($manual_url); ?>" target="_blank" rel="noopener noreferrer" class="button">
        Run Import Now
      </a>
    </p>

    <p><strong>Import endpoint:</strong><br>
      <code><?php echo esc_html($manual_url); ?></code>
    </p>

  </div>
<?php
}

/*
|--------------------------------------------------------------------------
| Manual Import Endpoint
|--------------------------------------------------------------------------
*/

add_action('admin_post_agromat_import', 'agromat_manual_import');
add_action('admin_post_nopriv_agromat_import', 'agromat_manual_import');

function agromat_manual_import() {
  $options = agromat_get_options();

  if (!isset($_GET['key']) || $_GET['key'] !== $options['import_key'])
    wp_die('Unauthorized', 403);

  $result = apply_filters(AGROMAT_IMPORT_HOOK, []);

  header('Content-Type: application/json');
  echo wp_json_encode($result);
  exit;
}
