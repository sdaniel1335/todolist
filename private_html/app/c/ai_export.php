<?php

require_once __DIR__ . DIRECTORY_SEPARATOR . 'todoist.php';

class ai_export extends App
{
  private $sql_bytes = 0;
  private $stage = '';
  private $row_count = 0;

  public function __construct()
  {
    parent::__construct(true);
  }

  public function download()
  {
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Referrer-Policy: no-referrer');
    $pin = $_GET['pin'];
    if (!preg_match('/^[0-9]{4}$/D', $pin)) {
      header('HTTP/1.1 404 Not Found');
      return;
    }

    // One shared limit per installation, independent of sessions and IPs.
    $file = @fopen(sys_get_temp_dir() . '/todolist-' . sha1(ROOT) . '.limit', 'c+');
    if (!$file || !flock($file, LOCK_EX)) {
      header('HTTP/1.1 503 Service Unavailable');
      return;
    }
    $failures = array();
    while (($line = fgets($file)) !== false) {
      if ((int) $line > time() - 900) {
        $failures[] = (int) $line;
      }
    }
    if (count($failures) >= 5) {
      fclose($file);
      header('HTTP/1.1 429 Too Many Requests');
      return;
    }

    $settings = $this->table('todolist_settings');
    $accounts = $this->table('todoist_accounts');
    $stmt = $this->db->prepare("SELECT s.user_id, a.api_key FROM $settings s
      LEFT JOIN $accounts a ON a.user_id = s.user_id WHERE s.export_pin = ?");
    $stmt->bind_param('s', $pin);
    $stmt->execute();
    $stmt->bind_result($user_id, $api_key);
    $found = $stmt->fetch();
    $stmt->close();
    if (!$found) {
      $failures[] = time();
      rewind($file);
      ftruncate($file, 0);
      fwrite($file, implode("\n", $failures) . "\n");
      fclose($file);
      header('HTTP/1.1 404 Not Found');
      return;
    }
    fclose($file);

    $single_user = $this->db->query('SELECT id FROM ' . $this->table('users') . ' LIMIT 2')->num_rows === 1;
    $this->stage = 'module discovery';
    register_shutdown_function(array($this, 'check_completion'));
    $tables = $this->tables();
    // Only allow a source discovered in install.sql or the virtual Todoist table.
    $part = isset($_GET['part']) ? $_GET['part'] : '';
    if (!is_string($part) || ($part !== '' && $part !== 'todoist' && !isset($tables[$part]))) {
      header('HTTP/1.1 404 Not Found');
      $this->stage = '';
      return;
    }
    $check = isset($_GET['check']) && $_GET['check'] === '1';
    if ($check) {
      echo "-- Tables: " . implode(', ', $tables) . "\n";
    } else {
      echo "-- SQL for AI analysis. Credentials are redacted.\n";
    }
    $summary = array();
    if (!$check && ($part === '' || $part === 'todoist')) {
      $this->stage = 'Todoist API';
      $summary[] = 'todoist=' . $this->dump_todoist($api_key);
    }
    foreach ($tables as $key => $name) {
      if ($part !== '' && $part !== $key) {
        continue;
      }
      $this->stage = $name;
      $this->row_count = 0;
      try {
        $this->dump_table($name, (int) $user_id, $single_user, $check);
        $summary[] = $name . '=' . $this->row_count;
      } catch (Exception $e) {
        $summary[] = $name . '=error(' . (int) $e->getCode() . ')';
        if (!$check) {
          $this->write_sql("-- Unavailable: $name\n");
        }
      }
    }

    if ($check) {
      echo "-- Rows: " . implode(', ', $summary) . "\n";
      echo "-- Todoist API: " . ($api_key ? 'configured' : 'not configured') . "\n";
      $this->stage = '';
      return;
    }
    echo "-- Rows: " . implode(', ', $summary) . "\n";
    echo "-- SQL bytes: " . $this->sql_bytes . "\n";
    echo "-- End of export\n";
    $this->stage = '';
  }

  public function check_completion()
  {
    if ($this->stage !== '') {
      error_log('AI export interrupted: ' . $this->stage . ', rows=' . $this->row_count);
    }
  }

  private function write_sql($sql)
  {
    $this->sql_bytes += strlen($sql);
    echo $sql;
  }

  private function dump_todoist($api_key)
  {
    $this->write_sql("\nCREATE TABLE `todoist` (`content` TEXT, `label` CHAR(1), `due_date` VARCHAR(64));\n");
    if (!$api_key) {
      $this->write_sql("-- Todoist is not configured.\n");
      return 'not configured';
    }
    try {
      $client = new Todoist($api_key);
      foreach ($client->getTasks() as $task) {
        $due = isset($task['due']['date']) ? $task['due']['date'] : null;
        $this->insert('`todoist`', array('content' => $task['content'], 'label' => $client->taskLabel($task), 'due_date' => $due));
      }
    } catch (Exception $e) {
      $this->write_sql("-- Todoist unavailable.\n");
      return 'unavailable';
    }
    return $this->row_count;
  }

  private function tables()
  {
    $dirs = array(ROOT);
    $root = isset($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
    $entries = $root ? @scandir($root) : false;
    if ($entries !== false) {
      foreach ($entries as $entry) {
        $dir = $root . DIRECTORY_SEPARATOR . $entry;
        if ($entry !== '.' && $entry !== '..' && is_file($dir . '/MODULE')) {
          $dirs[] = realpath($dir);
        }
      }
    }
    $tables = array();
    foreach (array_unique($dirs) as $dir) {
      if (!$dir || !is_file($dir . '/install.sql')) {
        continue;
      }
      $sql = @file_get_contents($dir . '/install.sql');
      if ($sql === false) {
        continue;
      }
      $sql = preg_replace('~/\*.*?\*/~s', '', $sql);
      preg_match_all('/^\h*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-z0-9_]+)`?\s*\(/im', $sql, $matches);
      foreach ($matches[1] as $name) {
        $tables[strtolower($name)] = $name;
      }
    }
    return $tables;
  }

  private function dump_table($name, $user_id, $single_user, $check)
  {
    $table = '`' . $this->table($name) . '`';
    $schema = $this->db->query("SHOW CREATE TABLE $table");
    if (!$schema) {
      throw new RuntimeException();
    }
    $definition = $schema->fetch_row();
    if (!$check) {
      $this->write_sql("\n" . $definition[1] . ";\n");
    }
    $columns = $this->db->query("SHOW COLUMNS FROM $table");
    $fields = array();
    $select = array();
    while ($column = $columns->fetch_assoc()) {
      $field = $column['Field'];
      $fields[strtolower($field)] = $field;
      $quoted = '`' . str_replace('`', '``', $field) . '`';
      $type = strtolower($column['Type']);
      // Keep binary columns in the schema without loading their contents into PHP.
      if (preg_match('/^(?:(?:tiny|medium|long)?blob|(?:var)?binary)\b/', $type)) {
        $select[] = "NULL AS $quoted";
        if (!$check) {
          $this->write_sql("-- Binary column omitted: $quoted\n");
        }
      } else {
        $select[] = $quoted;
      }
    }
    $where = '';
    if (strtolower($name) === 'users') {
      $where = " WHERE id = $user_id";
    } elseif (isset($fields['user_id'])) {
      $where = " WHERE user_id = $user_id";
    } elseif (!$single_user) {
      if (!$check) {
        $this->write_sql("-- Rows omitted: no user_id on a multi-user installation.\n");
      }
      return;
    }
    if ($check) {
      $count = $this->db->query("SELECT COUNT(*) FROM $table$where")->fetch_row();
      $this->row_count = (int) $count[0];
      return;
    }
    // Stream large modules instead of buffering the entire result in PHP.
    $rows = $this->db->query("SELECT " . implode(", ", $select) . " FROM $table$where", MYSQLI_USE_RESULT);
    if (!$rows) {
      throw new RuntimeException();
    }
    while ($row = $rows->fetch_assoc()) {
      $this->insert($table, $row);
    }
  }

  private function insert($table, $row)
  {
    $columns = array();
    $values = array();
    foreach ($row as $key => $value) {
      if (strtolower($key) === 'export_pin') {
        continue;
      }
      $columns[] = '`' . str_replace('`', '``', $key) . '`';
      if (preg_match('/password|passwd|secret|token|api_?key|private_?key|(^|_)pin($|_)/i', $key)) {
        $value = '[redacted]';
      }
      $values[] = $value === null ? 'NULL' : "'" . $this->db->real_escape_string($value) . "'";
    }
    $this->write_sql("INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ");\n");
    $this->row_count++;
  }
}
