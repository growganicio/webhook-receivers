<?php
// GrowGanic for XenForo: tests
// Copyright (C) 2026 CERION SRLS. GNU General Public License version 2 or later; see LICENSE.
//
// A stand-in for the parts of XenForo the add-on calls (not XenForo itself, and none of its code),
// with the signatures read from XenForo 2.3
// (XF::asVisitor(User, Closure), App::service($class, ...$args), Thread\CreatorService::setIsAutomated
// / setContent($title, $message, $format = true) / setDiscussionState / validate(&$errors) / save /
// sendNotifications, Post\EditorService::setMessage($message, $format = true), Thread\DeleterService::
// delete($type, $reason = ''), Manager::find / findOne($shortName, array $where), DataRegistry get / set,
// Util\File::getTempFile / copyFileToAbstractedPath, App::applyExternalDataUrl($path, $canonical)).
// It keeps its state in a JSON file so one test can make several requests. XF_STUB_MODE=22 drops the
// 2.3 class names (only the short names resolve), as on XenForo 2.2.

namespace {
    class XF
    {
        public static $version = '2.3.7';
        public static $versionId = 2030770;
        /** @var \XF\Pub\App */
        public static $app;
        public static $visitor;

        public static function app()
        {
            return self::$app;
        }

        public static function em()
        {
            return self::$app->em();
        }

        public static function registry()
        {
            return self::$app->registry();
        }

        public static function options()
        {
            return self::$app->options();
        }

        public static function visitor()
        {
            return self::$visitor;
        }

        public static function asVisitor(\XF\Entity\User $user, \Closure $action)
        {
            $old = self::$visitor;
            self::$visitor = $user;
            try {
                return $action();
            } finally {
                self::$visitor = $old;
            }
        }
    }
}

namespace XF\Store {
    class Store
    {
        public static $path;
        public static $data;

        public static function load()
        {
            self::$data = json_decode((string) @file_get_contents(self::$path), true) ?: [];
        }

        public static function save()
        {
            file_put_contents(self::$path, json_encode(self::$data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        public static function log($line)
        {
            self::$data['log'][] = $line;
            self::save();
        }
    }
}

namespace XF\Mvc\Entity {
    use XF\Store\Store;

    abstract class Entity
    {
        protected $values = [];
        protected $changed = [];
        public static $table;
        public static $key;

        public function __construct(array $values = [])
        {
            $this->values = $values;
        }

        public function __get($name)
        {
            $getter = 'get' . $name;
            if (method_exists($this, $getter)) {
                return $this->$getter();
            }
            if (!array_key_exists($name, $this->values)) {
                throw new \LogicException(static::class . " has no field $name");
            }

            return $this->values[$name];
        }

        public function __set($name, $value)
        {
            $this->set($name, $value);
        }

        public function __isset($name)
        {
            return isset($this->values[$name]) || method_exists($this, 'get' . $name);
        }

        public function set($name, $value, array $options = [])
        {
            if ($name === 'title' && static::class === 'XF\Entity\Thread' && strlen((string) $value) > 150 && empty($options['forceConstraint'])) {
                throw new \LogicException('title over 150 without forceConstraint');
            }
            $this->values[$name] = $value;
            $this->changed[$name] = true;
        }

        public function isChanged($name)
        {
            return !empty($this->changed[$name]);
        }

        public function toArray()
        {
            return $this->values;
        }

        public function save()
        {
            $table = static::$table;
            $key = static::$key;
            if (empty($this->values[$key])) {
                Store::$data['next'][$table] = (Store::$data['next'][$table] ?? 1000) + 1;
                $this->values[$key] = Store::$data['next'][$table];
            }
            Store::$data[$table][(string) $this->values[$key]] = $this->values;
            $this->changed = [];
            Store::save();

            return true;
        }
    }

    class Manager
    {
        protected static $map = [
            'XF:Forum' => 'XF\Entity\Forum',
            'XF:Thread' => 'XF\Entity\Thread',
            'XF:Post' => 'XF\Entity\Post',
            'XF:User' => 'XF\Entity\User',
            'XF:Admin' => 'XF\Entity\Admin',
            'XF:Node' => 'XF\Entity\Node',
        ];

        protected function classOf($shortName)
        {
            if (!isset(self::$map[$shortName])) {
                throw new \LogicException("unknown entity $shortName");
            }

            return self::$map[$shortName];
        }

        public function find($shortName, $id)
        {
            $class = $this->classOf($shortName);
            $row = Store::$data[$class::$table][(string) $id] ?? null;

            return $row ? new $class($row) : null;
        }

        public function findOne($shortName, array $where, $with = null)
        {
            $class = $this->classOf($shortName);
            foreach (Store::$data[$class::$table] ?? [] as $row) {
                $match = true;
                foreach ($where as $field => $value) {
                    if (!array_key_exists($field, $row) || $row[$field] != $value) {
                        $match = false;
                    }
                }
                if ($match) {
                    return new $class($row);
                }
            }

            return null;
        }
    }
}

namespace XF\Entity {
    use XF\Mvc\Entity\Entity;

    class Node extends Entity
    {
        public static $table = 'node';
        public static $key = 'node_id';
    }

    class Forum extends Entity
    {
        public static $table = 'forum';
        public static $key = 'node_id';

        public function getNode()
        {
            return \XF::em()->find('XF:Node', $this->values['node_id']);
        }
    }

    class User extends Entity
    {
        public static $table = 'user';
        public static $key = 'user_id';
    }

    class Admin extends Entity
    {
        public static $table = 'admin';
        public static $key = 'user_id';

        public function getUser()
        {
            return \XF::em()->find('XF:User', $this->values['user_id']);
        }
    }

    class Thread extends Entity
    {
        public static $table = 'thread';
        public static $key = 'thread_id';

        public function getFirstPost()
        {
            return \XF::em()->find('XF:Post', $this->values['first_post_id']);
        }

        public function getUser()
        {
            return \XF::em()->find('XF:User', $this->values['user_id']);
        }
    }

    class Post extends Entity
    {
        public static $table = 'post';
        public static $key = 'post_id';

        public function getUser()
        {
            return \XF::em()->find('XF:User', $this->values['user_id']);
        }
    }
}

namespace XF {
    use XF\Store\Store;

    class DataRegistry implements \ArrayAccess
    {
        public function get($keys)
        {
            return Store::$data['registry'][$keys] ?? null;
        }

        public function set($key, $value)
        {
            if (strlen($key) > 25) {
                throw new \LogicException("registry key over 25 bytes: $key");
            }
            Store::$data['registry'][$key] = $value;
            Store::save();
        }

        public function offsetExists($k): bool
        {
            return isset(Store::$data['registry'][$k]);
        }

        #[\ReturnTypeWillChange]
        public function offsetGet($k)
        {
            return $this->get($k);
        }

        public function offsetSet($k, $v): void
        {
            $this->set($k, $v);
        }

        public function offsetUnset($k): void
        {
            unset(Store::$data['registry'][$k]);
        }
    }

    class Router
    {
        public function buildLink($link, $data = null)
        {
            if ($link !== 'canonical:threads') {
                throw new \LogicException("unexpected link $link");
            }
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($data->title)), '-');

            return (getenv('XF_BASE_URL') ?: 'https://www.forum.test') . '/threads/' . $slug . '.' . $data->thread_id . '/';
        }
    }
}

namespace XF\Util {
    class File
    {
        public static $root;

        public static function getTempFile($autoCleanUp = true)
        {
            return tempnam(sys_get_temp_dir(), 'xf');
        }

        public static function copyFileToAbstractedPath($file, $abstractedPath, array $config = [])
        {
            if (strpos($abstractedPath, 'data://') !== 0) {
                throw new \LogicException("unexpected path $abstractedPath");
            }
            $target = self::$root . '/data/' . substr($abstractedPath, 7);
            @mkdir(dirname($target), 0777, true);

            return copy($file, $target);
        }
    }
}

namespace XF\Service {
    abstract class AbstractService
    {
        protected $app;
        protected $performValidations = true;
        protected $errors = [];

        public function setPerformValidations($perform)
        {
            $this->performValidations = (bool) $perform;
        }

        public function validate(&$errors = [])
        {
            $errors = $this->_validate();

            return !$errors;
        }

        abstract protected function _validate();
    }
}

namespace XF\Service\Thread {
    use XF\Store\Store;

    class Creator extends \XF\Service\AbstractService
    {
        protected $forum;
        protected $thread = [];
        protected $message = null;
        protected $logIp = true;

        public function __construct($app, \XF\Entity\Forum $forum)
        {
            $this->app = $app;
            $this->forum = $forum;
            $visitor = \XF::visitor();
            if (!$visitor) {
                throw new \LogicException('Thread creator made with no visitor');
            }
            $this->thread = [
                'node_id' => $forum->node_id,
                'user_id' => $visitor->user_id,
                'username' => $visitor->username,
                'discussion_state' => 'visible',
                'discussion_open' => 1,
                'title' => '',
            ];
        }

        public function logIp($logIp)
        {
            $this->logIp = $logIp;
        }

        public function setIsAutomated()
        {
            $this->logIp(false);
            $this->setPerformValidations(false);
        }

        public function setContent($title, $message, $format = true)
        {
            if (!$this->performValidations) {
                $title = substr($title, 0, 150);
            }
            $this->thread['title'] = $title;
            // The forum's message length limit (XenForo's default is 10,000 characters) binds only
            // when validations run, which is why the add-on must call setIsAutomated first.
            if ($this->performValidations && strlen($message) > 10000) {
                $this->errors['message'] = 'Please enter a message with no more than 10,000 characters.';

                return false;
            }
            $this->message = $message;

            return true;
        }

        public function setDiscussionState($discussionState)
        {
            if (!in_array($discussionState, ['visible', 'moderated', 'deleted'], true)) {
                throw new \LogicException("bad state $discussionState");
            }
            $this->thread['discussion_state'] = $discussionState;
        }

        protected function _validate()
        {
            $errors = $this->errors;
            if (trim($this->thread['title']) === '') {
                $errors['title'] = 'Please enter a valid title.';
            }
            if (strlen($this->thread['title']) > 150) {
                $errors['title'] = 'Please enter a title using 150 characters or fewer.';
            }
            if ($this->message === null || trim($this->message) === '') {
                $errors['message'] = 'Please enter a valid message.';
            }

            return $errors;
        }

        public function save()
        {
            if ($this->_validate()) {
                throw new \LogicException('save() with errors');
            }
            $thread = new \XF\Entity\Thread($this->thread + ['first_post_id' => 0, 'post_date' => time()]);
            $thread->save();
            $post = new \XF\Entity\Post([
                'thread_id' => $thread->thread_id,
                'user_id' => $this->thread['user_id'],
                'username' => $this->thread['username'],
                'message' => $this->message,
                'message_state' => 'visible',
                'ip_logged' => $this->logIp,
            ]);
            $post->save();
            $thread->set('first_post_id', $post->post_id);
            $thread->save();
            Store::log('created thread ' . $thread->thread_id . ' by ' . $this->thread['username'] . ' state ' . $this->thread['discussion_state']);

            return $thread;
        }

        public function sendNotifications()
        {
            Store::log('notified for thread');
        }
    }

    class Deleter extends \XF\Service\AbstractService
    {
        protected $thread;

        public function __construct($app, \XF\Entity\Thread $thread)
        {
            $this->app = $app;
            $this->thread = $thread;
        }

        public function delete($type, $reason = '')
        {
            if ($type !== 'soft') {
                throw new \LogicException('only soft deletes are expected');
            }
            $this->thread->set('discussion_state', 'deleted');
            $this->thread->save();
            Store::log('soft deleted thread ' . $this->thread->thread_id . ' by ' . \XF::visitor()->username . ' reason ' . $reason);

            return true;
        }

        protected function _validate()
        {
            return [];
        }
    }
}

namespace XF\Service\Post {
    use XF\Store\Store;

    class Editor extends \XF\Service\AbstractService
    {
        protected $post;
        protected $message;

        public function __construct($app, \XF\Entity\Post $post)
        {
            $this->app = $app;
            $this->post = $post;
        }

        public function setIsAutomated()
        {
            $this->setPerformValidations(false);
        }

        public function setMessage($message, $format = true)
        {
            if ($this->performValidations && strlen($message) > 10000) {
                $this->errors['message'] = 'Please enter a message with no more than 10,000 characters.';

                return false;
            }
            $this->message = $message;

            return true;
        }

        protected function _validate()
        {
            return $this->errors;
        }

        public function save()
        {
            $this->post->set('message', $this->message);
            $this->post->save();
            Store::log('edited post ' . $this->post->post_id . ' as ' . \XF::visitor()->username);

            return $this->post;
        }
    }
}

namespace XF\Pub {
    use XF\Store\Store;

    class App
    {
        protected $em;
        protected $registry;
        protected $options;

        public function __construct(array $options)
        {
            $this->em = new \XF\Mvc\Entity\Manager();
            $this->registry = new \XF\DataRegistry();
            $this->options = new \ArrayObject($options, \ArrayObject::ARRAY_AS_PROPS);
        }

        public function em()
        {
            return $this->em;
        }

        public function registry()
        {
            return $this->registry;
        }

        public function options()
        {
            return $this->options;
        }

        public function router($type = null)
        {
            return new \XF\Router();
        }

        public function applyExternalDataUrl($externalPath, $canonical = false)
        {
            return ($canonical ? (getenv('XF_BASE_URL') ?: 'https://www.forum.test') : '') . '/data/' . $externalPath;
        }

        public function service($class, ...$arguments)
        {
            $short = [
                'XF:Thread\Creator' => 'XF\Service\Thread\Creator',
                'XF:Thread\Deleter' => 'XF\Service\Thread\Deleter',
                'XF:Post\Editor' => 'XF\Service\Post\Editor',
            ];
            if (isset($short[$class])) {
                $class = $short[$class];
            } elseif (!class_exists($class)) {
                throw new \LogicException("this XenForo has no class $class");
            }
            Store::log('service ' . $class);

            return new $class($this, ...$arguments);
        }
    }
}

namespace {
    // XenForo 2.3 names its services with a Service suffix; 2.2 does not have those names.
    if (getenv('XF_STUB_MODE') !== '22') {
        class_alias('XF\Service\Thread\Creator', 'XF\Service\Thread\CreatorService');
        class_alias('XF\Service\Thread\Deleter', 'XF\Service\Thread\DeleterService');
        class_alias('XF\Service\Post\Editor', 'XF\Service\Post\EditorService');
    }
}
