<?php

require_once __DIR__
  . DIRECTORY_SEPARATOR
  . 'todoist.php';

class Pages extends App
{
  public function __construct()
  {
    parent::__construct();
  }

  public function index()
  {
    $user_id = auth_user_id();
    $todoist_tasks = array();
    $todoist_today_ids = array();
    $todoist_error = '';
    $todoist = new Todoist();
    $has_todoist_api_key = $todoist->hasApiKey();

    if ($has_todoist_api_key) {
      try {
        $todoist_tasks = $todoist->getTasks();
        $today_tasks = $todoist->getTodayTasks();

        foreach ($today_tasks as $task) {
          if (isset($task['id'])) {
            $todoist_today_ids[(string) $task['id']] = true;
          }
        }

        $due_dates = array();
        $positions = array();

        foreach ($todoist_tasks as $position => &$task) {
          $task['_managed_label'] = $todoist->taskLabel($task);
          $due_dates[] = isset($task['due']['date']) && $task['due']['date'] !== ''
            ? $task['due']['date']
            : '9999-12-31T23:59:59';
          $positions[] = $position;
        }
        unset($task);

        if (!empty($todoist_tasks)) {
          // Keep Todoist's original order when due dates are equal.
          array_multisort(
            $due_dates, SORT_ASC, SORT_STRING,
            $positions, SORT_ASC, SORT_NUMERIC,
            $todoist_tasks
          );
        }
      } catch (Exception $e) {
        $todoist_error = $e->getMessage();
      }
    }

    $show_all_archive_rows = 0;
    $stmt = $this->db->prepare(
      'SELECT show_all_archive_rows, export_pin FROM ' . $this->table('todolist_settings') . ' WHERE user_id = ?'
    );
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->bind_result($show_all_archive_rows, $export_pin);
    $stmt->fetch();
    $stmt->close();

    $todolist_tasks = array();
    $stmt = $this->db->prepare(
      'SELECT id, content, label, created_at FROM '
      . $this->table('todolist')
      . ' WHERE user_id = ? ORDER BY created_at DESC, id DESC'
      . ($show_all_archive_rows ? '' : ' LIMIT 100')
    );
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->bind_result($id, $content, $label, $created_at);

    while ($stmt->fetch()) {
      $todolist_tasks[] = array(
        'id' => (int) $id,
        'content' => $content,
        'label' => $label,
        'created_at' => $created_at
      );
    }

    $stmt->close();

    $this->set(
      array(
        'title' => APP_TITLE,
        'export_pin' => $export_pin,
        'todoist_tasks' => $todoist_tasks,
        'todoist_today_ids' => $todoist_today_ids,
        'todoist_error' => $todoist_error,
        'has_todoist_api_key' => $has_todoist_api_key,
        'todolist_tasks' => $todolist_tasks,
        'show_all_archive_rows' => (bool) $show_all_archive_rows
      )
    );

    $this->render('pages/index');
  }
}
