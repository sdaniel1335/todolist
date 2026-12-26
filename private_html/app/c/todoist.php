<?php

class Todoist extends App
{
  private $api_key = '';
  private $base_url = 'https://api.todoist.com/api/v1';

  public function __construct($api_key = null)
  {
    parent::__construct($api_key !== null);

    if ($api_key === null) {
      $api_key = $this->loadApiKey(auth_user_id());
    }

    $this->api_key = trim((string) $api_key);
  }

  public function hasApiKey()
  {
    return $this->api_key !== '';
  }

  public function taskPost()
  {
    $this->requireLogin();
    $this->requireCsrf();

    $action = isset($_POST['action']) ? $_POST['action'] : '';
    $task_id = isset($_POST['task_id']) ? trim($_POST['task_id']) : '';

    if ($action !== 'create' && $task_id === '') {
      $this->flash('error', lang('MISSING_TODOIST_TASK_ID'));
      $this->redirect('/');
    }

    if (!$this->hasApiKey()) {
      $this->flash('error', lang('SET_YOUR_TODOIST_API_KEY_FIRST'));
      $this->redirect('/todoist');
    }

    try {
      if ($action === 'create') {
        $this->createTask(
          $this->postContent(),
          $this->postLabel(),
          true
        );
        $this->flash('success', lang('TODOIST_TASK_ADDED_TO_TODAY'));
      } elseif ($action === 'complete') {
        $this->closeTask($task_id);
        $this->flash('success', lang('TODOIST_TASK_COMPLETED'));
      } elseif ($action === 'delete') {
        $this->deleteTask($task_id);
        $this->flash('success', lang('TODOIST_TASK_DELETED'));
      } elseif ($action === 'update') {
        $this->updateTask(
          $task_id,
          $this->postContent(),
          $this->postLabel(),
          $this->postDueDate()
        );
        $this->flash('success', lang('TODOIST_TASK_UPDATED'));
      } elseif ($action === 'to_todolist') {
        $this->moveToTodolist(
          $task_id,
          $this->postContent(),
          $this->postLabel()
        );
        $this->flash('success', lang('TASK_MOVED_TO_TODOLIST'));
      } else {
        $this->flash('error', lang('UNKNOWN_TODOIST_ACTION'));
      }
    } catch (Exception $e) {
      $this->flash('error', $e->getMessage());
    }

    $this->redirect('/');
  }

  public function getTasks()
  {
    $this->requireApiKey();

    return $this->getPaginated('/tasks', array('limit' => 200));
  }

  public function getTodayTasks()
  {
    $this->requireApiKey();

    return $this->getPaginated(
      '/tasks/filter',
      array(
        'query' => 'today',
        'limit' => 200
      )
    );
  }

  public function getTask($task_id)
  {
    $this->requireApiKey();

    return $this->request(
      'GET',
      '/tasks/' . rawurlencode($task_id)
    );
  }

  public function createTask($content, $label = '', $today = false)
  {
    $this->requireApiKey();

    $data = array(
      'content' => $content
    );

    if ($label !== '') {
      $data['labels'] = array($this->normalizeLabel($label));
    }

    if ($today) {
      $data['due_string'] = 'today';
    }

    return $this->request(
      'POST',
      '/tasks',
      $data
    );
  }

  public function updateTask($task_id, $content, $label = '', $due_date = null)
  {
    $this->requireApiKey();

    $task = $this->getTask($task_id);
    $labels = array();

    if (is_array($task) && isset($task['labels']) && is_array($task['labels'])) {
      foreach ($task['labels'] as $current_label) {
        if (!$this->isManagedLabel($current_label)) {
          $labels[] = $current_label;
        }
      }
    }

    $label = $this->normalizeLabel($label);

    if ($label !== '') {
      $labels[] = $label;
    }

    $data = array('content' => $content, 'labels' => $labels);
    $current_due_date = isset($task['due']['date'])
      ? substr($task['due']['date'], 0, 10)
      : '';

    // Preserve existing times and recurrence when the date is unchanged.
    if ($due_date !== null && $due_date !== $current_due_date) {
      if ($due_date === '') {
        $data['due_string'] = 'no date';
      } else {
        $data['due_date'] = $due_date;
      }
    }

    return $this->request('POST', '/tasks/' . rawurlencode($task_id), $data);
  }

  public function closeTask($task_id)
  {
    $this->requireApiKey();

    return $this->request(
      'POST',
      '/tasks/' . rawurlencode($task_id) . '/close'
    );
  }

  public function deleteTask($task_id)
  {
    $this->requireApiKey();

    return $this->request(
      'DELETE',
      '/tasks/' . rawurlencode($task_id)
    );
  }

  public function taskLabel($task)
  {
    if (!is_array($task) || !isset($task['labels']) || !is_array($task['labels'])) {
      return '';
    }

    foreach ($task['labels'] as $label) {
      if ($this->isManagedLabel($label)) {
        return strtoupper($label);
      }
    }

    return '';
  }

  private function moveToTodolist($task_id, $content, $label)
  {
    $user_id = auth_user_id();
    $this->db->autocommit(false);

    try {
      $stmt = $this->db->prepare(
        'INSERT INTO '
        . $this->table('todolist')
        . ' (user_id, content, label) VALUES (?, ?, ?)'
      );
      $stmt->bind_param('iss', $user_id, $content, $label);
      $stmt->execute();
      $stmt->close();

      $this->deleteTask($task_id);

      $this->db->commit();
      $this->db->autocommit(true);
    } catch (Exception $e) {
      $this->db->rollback();
      $this->db->autocommit(true);
      throw $e;
    }
  }

  private function postContent()
  {
    $content = isset($_POST['content']) ? trim($_POST['content']) : '';

    if ($content === '') {
      throw new RuntimeException(lang('TASK_CONTENT_IS_REQUIRED'));
    }

    return $content;
  }

  private function postLabel()
  {
    $label = isset($_POST['label']) ? trim($_POST['label']) : '';

    return $this->normalizeLabel($label);
  }

  private function postDueDate()
  {
    if (!isset($_POST['due_date'])) {
      return null;
    }

    $date = trim($_POST['due_date']);

    if ($date === '') {
      return '';
    }

    if (
      !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $date, $parts)
      || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
    ) {
      throw new RuntimeException(lang('INVALID_DUE_DATE'));
    }

    return $date;
  }

  private function normalizeLabel($label)
  {
    $label = strtoupper(trim((string) $label));

    if ($label === '') {
      return '';
    }

    if (!in_array($label, array('B', 'P', 'W'), true)) {
      throw new RuntimeException(lang('INVALID_TASK_LABEL'));
    }

    return $label;
  }

  private function isManagedLabel($label)
  {
    return in_array(
      strtoupper((string) $label),
      array('B', 'P', 'W'),
      true
    );
  }

  private function loadApiKey($user_id)
  {
    $stmt = $this->db->prepare(
      'SELECT api_key FROM '
      . $this->table('todoist_accounts')
      . ' WHERE user_id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->bind_result($api_key);

    $value = $stmt->fetch() ? $api_key : '';
    $stmt->close();

    return $value;
  }

  private function requireApiKey()
  {
    if (!$this->hasApiKey()) {
      throw new RuntimeException(lang('SET_YOUR_TODOIST_API_KEY_FIRST'));
    }
  }

  private function getPaginated($path, $params)
  {
    $items = array();
    $cursor = null;

    do {
      $query = $params;

      if ($cursor !== null && $cursor !== '') {
        $query['cursor'] = $cursor;
      }

      $response = $this->request('GET', $path, null, $query);

      if (!isset($response['results']) || !is_array($response['results'])) {
        throw new RuntimeException(lang('UNEXPECTED_RESPONSE_FROM_TODOIST'));
      }

      foreach ($response['results'] as $item) {
        $items[] = $item;
      }

      $cursor = isset($response['next_cursor'])
        ? $response['next_cursor']
        : null;
    } while ($cursor !== null && $cursor !== '');

    return $items;
  }

  private function request($method, $path, $data = null, $query = array())
  {
    if (!function_exists('curl_init')) {
      throw new RuntimeException(lang('THE_CURL_PHP_EXTENSION_IS_REQUIRED_FOR_TODOIST'));
    }

    $url = $this->base_url . $path;

    if (!empty($query)) {
      $url .= '?' . http_build_query($query, '', '&');
    }

    $ch = curl_init($url);

    $headers = array(
      'Authorization: Bearer ' . $this->api_key,
      'Accept: application/json'
    );

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    if ($method === 'POST') {
      curl_setopt($ch, CURLOPT_POST, true);
    } elseif ($method !== 'GET') {
      curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }

    if ($data !== null) {
      $payload = json_encode($data);

      if ($payload === false) {
        curl_close($ch);
        throw new RuntimeException(lang('COULD_NOT_ENCODE_TODOIST_REQUEST'));
      }

      $headers[] = 'Content-Type: application/json';
      curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
      curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }

    $body = curl_exec($ch);

    if ($body === false) {
      $error = curl_error($ch);
      curl_close($ch);
      throw new RuntimeException(lang('TODOIST_REQUEST_FAILED') . $error);
    }

    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($status < 200 || $status >= 300) {
      $message = lang('TODOIST_API_RETURNED_HTTP') . $status . '.';
      $decoded_error = json_decode($body, true);

      if (is_array($decoded_error)) {
        if (isset($decoded_error['error']) && is_string($decoded_error['error'])) {
          $message .= ' ' . $decoded_error['error'];
        } elseif (isset($decoded_error['message']) && is_string($decoded_error['message'])) {
          $message .= ' ' . $decoded_error['message'];
        }
      }

      throw new RuntimeException($message);
    }

    if ($body === '' || $body === 'null') {
      return null;
    }

    $decoded = json_decode($body, true);

    if ($decoded === null && trim($body) !== 'null') {
      throw new RuntimeException(lang('COULD_NOT_DECODE_TODOIST_RESPONSE'));
    }

    return $decoded;
  }
}
