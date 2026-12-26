<?php

class Settings extends App
{
  public function export_post()
  {
    $this->requireCsrf();
    $pin = isset($_POST['pin']) ? $_POST['pin'] : null;
    if (!is_string($pin) || ($pin !== '' && !preg_match('/^[0-9]{4}$/D', $pin))) {
      $this->flash('error', lang('EXPORT_PIN_ERROR'));
      $this->redirect('/');
    }

    $user_id = auth_user_id();
    $table = $this->table('todolist_settings');
    // A duplicate PIN must never update another user's settings.
    $this->db->query("INSERT IGNORE INTO $table (user_id) VALUES ($user_id)");
    $stmt = $this->db->prepare("UPDATE $table SET export_pin = NULLIF(?, '') WHERE user_id = ?");
    $stmt->bind_param('si', $pin, $user_id);
    try {
      $saved = $stmt->execute();
    } catch (mysqli_sql_exception $e) {
      $saved = false;
    }
    $stmt->close();
    if (!$saved) {
      $this->flash('error', lang('EXPORT_PIN_ERROR'));
    }
    $this->redirect('/');
  }

  public function archive_post()
  {
    $this->requireLogin();
    $this->requireCsrf();

    $user_id = auth_user_id();
    $show_all_archive_rows = isset($_POST['show_all_archive_rows'])
      && $_POST['show_all_archive_rows'] === '1' ? 1 : 0;

    $stmt = $this->db->prepare(
      'INSERT INTO ' . $this->table('todolist_settings')
      . ' (user_id, show_all_archive_rows) VALUES (?, ?)'
      . ' ON DUPLICATE KEY UPDATE show_all_archive_rows = VALUES(show_all_archive_rows)'
    );
    $stmt->bind_param('ii', $user_id, $show_all_archive_rows);
    $stmt->execute();
    $stmt->close();

    $this->redirect('/');
  }

  public function todoist()
  {
    $this->requireLogin();

    $user_id = auth_user_id();

    $stmt = $this->db->prepare(
      'SELECT id FROM '
      . $this->table('todoist_accounts')
      . ' WHERE user_id = ? LIMIT 1'
    );

    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->bind_result($account_id);

    $has_api_key = $stmt->fetch();
    $stmt->close();

    $this->set(
      array(
        'title' => lang('TODOIST_API_KEY'),
        'has_api_key' => (bool) $has_api_key
      )
    );

    $this->render('settings/todoist');
  }

  public function todoistPost()
  {
    $this->requireLogin();
    $this->requireCsrf();

    $api_key = isset($_POST['api_key'])
      ? trim($_POST['api_key'])
      : '';

    if ($api_key === '') {
      $this->flash('error', lang('THE_TODOIST_API_KEY_IS_REQUIRED'));
      $this->redirect('/todoist');
    }

    if (strlen($api_key) > 255) {
      $this->flash('error', lang('THE_TODOIST_API_KEY_IS_TOO_LONG'));
      $this->redirect('/todoist');
    }

    $user_id = auth_user_id();

    $stmt = $this->db->prepare(
      'INSERT INTO '
      . $this->table('todoist_accounts')
      . ' (user_id, api_key) VALUES (?, ?)'
      . ' ON DUPLICATE KEY UPDATE api_key = VALUES(api_key)'
    );

    $stmt->bind_param('is', $user_id, $api_key);
    $stmt->execute();
    $stmt->close();

    $this->flash('success', lang('TODOIST_API_KEY_SAVED'));
    $this->redirect('/todoist');
  }
}
