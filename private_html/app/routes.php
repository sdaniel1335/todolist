<?php

return array(
  'GET' => array(
    '/export/{pin}' => array(
      'controller' => 'ai_export',
      'class' => 'ai_export',
      'action' => 'download'
    ),
    '/' => array(
      'controller' => 'pages',
      'class' => 'Pages',
      'action' => 'index'
    ),
    '/login' => array(
      'controller' => 'auth',
      'class' => 'Auth',
      'action' => 'login'
    ),
    '/password' => array(
      'controller' => 'auth',
      'class' => 'Auth',
      'action' => 'password'
    ),
    '/todoist' => array(
      'controller' => 'settings',
      'class' => 'Settings',
      'action' => 'todoist'
    )
  ),
  'POST' => array(
    '/settings/export' => array(
      'controller' => 'settings',
      'class' => 'Settings',
      'action' => 'export_post'
    ),
    '/settings/archive' => array(
      'controller' => 'settings',
      'class' => 'Settings',
      'action' => 'archive_post'
    ),
    '/login' => array(
      'controller' => 'auth',
      'class' => 'Auth',
      'action' => 'loginPost'
    ),
    '/logout' => array(
      'controller' => 'auth',
      'class' => 'Auth',
      'action' => 'logout'
    ),
    '/password' => array(
      'controller' => 'auth',
      'class' => 'Auth',
      'action' => 'passwordPost'
    ),
    '/todoist' => array(
      'controller' => 'settings',
      'class' => 'Settings',
      'action' => 'todoistPost'
    ),
    '/todoist/task' => array(
      'controller' => 'todoist',
      'class' => 'Todoist',
      'action' => 'taskPost'
    ),
    '/todolist/task' => array(
      'controller' => 'tasks',
      'class' => 'Tasks',
      'action' => 'todolistPost'
    )
  )
);
