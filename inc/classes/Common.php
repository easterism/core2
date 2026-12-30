<?php
require_once 'Acl.php';
require_once 'Emitter.php';

use Core2\Registry;
use Core2\Emitter;
use Core2\Tool;
use Core2\Error;

/**
 * Class Common
 * @property StdClass        $acl
 * @property Zend_Config_Ini $moduleConfig
 * @property CoreController  $modAdmin
 */
class Common extends \Core2\Acl {

	protected $path;

    /**
     * @var StdClass
     */
	protected $auth;
	protected $actionURL;
	protected $resId;

	private $AR = array(
        'module',
        'action'
    );


    /**
     * Common constructor.
     */
	public function __construct() {

		parent::__construct();
        $reg     = Registry::getInstance();

        $this->path      = 'mod/' . $this->module . '/';
        if ($reg->isRegistered('auth')) $this->auth = $reg->get('auth');
        $this->resId     = $this->module;
        $this->actionURL = "?module=" . $this->module;

        $context = $reg->isRegistered('context') ? $reg->get('context') : ['admin'];
        if ( ! empty($context[1]) && $context[1] !== 'index') {
			$this->resId     .= '_' . $context[1];
			$this->actionURL .= "&action=" . $context[1];
		}
	}


    /**
     * Ищет перевод для строки $str
     * @param string $str
     * @param array  $data
     * @param string $module
     * @return string
     */
    public function _($str, $data = [], $module = '') {

        // DEPRECATED
        if ($data && is_string($data) && ! $module) {
            $module = $data;
        }

        $module = $module ?: $this->module;

        if ($module === 'admin') {
            $module = 'core2';
        }

        $str = $this->translate->tr($str, $module);

        // Замена переменных (%s) в тексте
        if ($data && is_array($data)) {
            $str = call_user_func_array('sprintf', [$str, ...$data]);
        }

        return $str;
    }


    /**
     * @return mixed
     * @throws Zend_Exception
     */
    public function getInvoker() {
        return $this->module;
    }


    /**
     * Автоматическое подключение других модулей
     * инстансы подключенных объектов хранятся в массиве $_p
     *
     * @param string $k
     * @return Common|null|Zend_Db_Adapter_Abstract|CoreController|mixed
     * @throws Exception
     */
    public function __get($k) {
        $reg = Registry::getInstance();
        if ($reg->isRegistered($k)) { //для стандартных объектов
            return $reg->get($k);
        }
        if ($reg->isRegistered($k . "|")) { //подстараховка от случайной перезаписи ключа
            return $reg->get($k . "|");
        }

		//исключение для герета базы или кеша, выполняется всегда
		if (in_array($k, ['db', 'db2', 'cache', 'translate', 'log', 'core_config', 'fact'])) {
            return parent::__get($k);
		}
		//геттер для модели
		if (strpos($k, 'data') === 0) {
			return parent::__get($k);
		}
        elseif (strpos($k, 'worker') === 0) {
            return parent::__get($k);
        }

		$v = NULL;


        if ($k === 'moduleConfig') {
            $km = $k . "|" . $this->module;
            if ($reg->isRegistered($km)) {
                return $reg->get($km);
            }
            $module_config = $this->getModuleConfig($this->module);

            if ($module_config === false) {
                Error::Exception($this->_("Не найден конфигурационный файл модуля."), 500);
            } else {
                $reg->set($k . "|" . $this->module, $module_config);
                return $module_config;
            }
        }
        // Получение экземпляра контроллера указанного модуля
        elseif (strpos($k, 'mod') === 0) {
            $module = strtolower(substr($k, 3));
            if ($module === 'admin') {
                require_once(DOC_ROOT . 'core2/inc/CoreController.php');
                $v         = new CoreController();
            }
            elseif ($location = $this->getModuleLocation($module)) {
                if (!$this->isModuleActive($module)) {
                    throw new Exception(sprintf($this->translate->tr("Модуль \"%s\" отключен."), $module));
                }
                $cl              = ucfirst($k) . 'Controller';
                $controller_file = $location . '/' . $cl . '.php';

                if (!file_exists($controller_file)) {
                    throw new Exception(sprintf($this->translate->tr("Модуль \"%s\" сломан. Не найден файл контроллера - %s"), $module, $controller_file));
                }

                $autoload_file = $location . "/vendor/autoload.php";
                if (file_exists($autoload_file)) {
                    require_once($autoload_file);
                }

                require_once($controller_file);

                if (!class_exists($cl)) {
                    throw new Exception(sprintf($this->translate->tr("Модуль \"%s\" сломан. Не найден класс контроллера."), $module));
                }

                $v = new $cl();
                // $v->module = $module;

            } else {
                throw new Exception(sprintf($this->translate->tr("Модуль \"%s\" не найден"), $module));
            }
        }

        // Получение экземпляра плагина для указанного модуля
        elseif (strpos($k, 'plugin') === 0) {
            $plugin = ucfirst(substr($k, 6));
            $module = $this->module;
            $location = $this->getModuleLocation($module);
            $plugin_file = "{$location}/Plugins/{$plugin}.php";
            if (!file_exists($plugin_file)) {
                throw new Exception(sprintf($this->translate->tr("Плагин \"%s\" не найден."), $plugin));
            }
            require_once("CommonPlugin.php");
            require_once($plugin_file);
            $temp = "\\" . $module . "\\Plugins\\" . $plugin;
            $v = new $temp();
            $v->setModule($this->module);
        }

        // Получение экземпляра api класса указанного модуля
        elseif (strpos($k, 'api') === 0) {
            $module = strtolower(substr($k, 3));
            if ($k == 'api') {
                $module = $this->module;
            }
            if ($module != 'Admin') {
                if (!$this->isModuleActive($module)) {
                    return new stdObject();
                }
            }
            $location = $module == 'Admin'
                ? DOC_ROOT . "core2/mod/admin"
                : $this->getModuleLocation($module);
            if ($location) {

                $module     = ucfirst($module);
                $module_api = "Mod{$module}Api";

                if ( ! file_exists("{$location}/{$module_api}.php")) {
                    return new stdObject();

                } else {
                    $autoload_file = $location . "/vendor/autoload.php";

                    if (file_exists($autoload_file)) {
                        require_once($autoload_file);
                    }

                    require_once "CommonApi.php";
                    require_once "{$location}/{$module_api}.php";

                    $api = new $module_api();
                    if ( ! is_subclass_of($api, 'CommonApi')) {
                        return new stdObject();
                    }

                    $v = $api;
                }
            } else {
                return new stdObject();
            }
        }
        else {
            //$v = new \Laminas\Stdlib\ArrayObject();
        }

        $reg->set($k . "|", $v);

		return $v;
	}


    /**
     * Запуск расчета цен спецификаций для калькуляции
     * @param string $module
     * @param string $method
     * @param array  $params
     * @return string
     * @throws Exception
     */
    public function startCli(string $module, string $method, array $params = []): string {

        if ( ! function_exists('exec')) {
            throw new \Exception("function 'exec' not found");
        }

        $php_path = $this->config->php && $this->config->php->path ? $this->config->php->path : '';

        if ( ! $php_path) {
            $system_php_path = exec('which php');
            if ( ! empty($system_php_path)) {
                $php_path = $system_php_path;
            } else {
                throw new \Exception('php not found');
            }
        }

        $cmd = sprintf(
            '%s %s --module %s --action %s --section %s',
            $php_path,
            DOC_ROOT . 'core2/cli.php',
            $module,
            $method,
            $this->config->system ? $this->config->system->host : '',
        );

        foreach ($params as $param) {
            $cmd .= " -p '{$param}'";
        }

        $output = [];
        exec($cmd, $output);

        return trim(implode('', $output));
    }


    /**
     * Запуск метода cli в отдельном процессе
     * @param string      $module
     * @param string      $method
     * @param array       $params
     * @param string|null $log_file путь к файлу, куда писать stdout/stderr процесса
     *                              (null — вывод отбрасывается)
     * @return int PID
     * @throws Exception
     */
    public function startCliBg(string $module, string $method, array $params = [], ?string $log_file = null): int {

        if ( ! function_exists('exec')) {
            throw new \Exception("function 'exec' not found");
        }

        $php_path = $this->config->php && $this->config->php->path ? $this->config->php->path : '';

        if ( ! $php_path) {
            $system_php_path = exec('which php');
            if ( ! empty($system_php_path)) {
                $php_path = $system_php_path;
            } else {
                throw new \Exception('php not found');
            }
        }

        if ($log_file !== null) {
            $log_dir = dirname($log_file);

            if ( ! is_dir($log_dir)) {
                throw new \Exception("Папка для логов не найдена: {$log_dir}");
            }
            if ( ! is_writable($log_dir)) {
                throw new \Exception("Папка для логов недоступна для записи: {$log_dir}");
            }
        }

        $cmd = sprintf(
            '%s %s --module %s --action %s --section %s',
            $php_path,
            DOC_ROOT . 'core2/cli.php',
            $module,
            $method,
            $this->config->system ? $this->config->system->host : '',
        );

        foreach ($params as $param) {
            $cmd .= " -p '{$param}'";
        }

        $output = $log_file !== null
            ? '> ' . escapeshellarg($log_file) . ' 2>&1'
            : '> /dev/null 2>&1';

        $cmd .= " {$output} & echo $!";

        $output = [];
        exec($cmd, $output);

        return (int)trim(current($output));
    }


	/**
	 * Check if $r in available request. If no, unset request key
	 * @param array $r - key->value array
	 */
	protected function checkRequest(Array $r) {
		$r = array_merge($this->AR, $r); //TODO сдалать фильтр для запросов
		foreach ($_REQUEST as $k => $v) {
			if (!in_array($k, $r)) {
				unset($_REQUEST[$k]);
			}
		}
	}


	/**
	 * Print link to CSS file
	 * @param string $href - CSS filename
	 */
	protected function printCss($href) {
        Tool::printCss($href);
	}


	/**
	 * Print link to CSS file
     * @param string $module module name
	 * @param string $href   CSS filename
     * @throws \Exception
	 */
	protected function printCssModule($module, $href): void {

        $src_mod = $this->getModuleLoc($module);
        Tool::printCss($src_mod . $href);
	}


	/**
	 * link to CSS file
     * @param string $module module name
	 * @param string $href   CSS filename
     * @throws \Exception
	 */
	protected function getCssModule(string $module, string $href): string {

        $src_mod = $this->getModuleLoc($module);
        return Tool::getCss($src_mod . $href);
	}


	/**
	 * Print link to JS file
	 * @param string $src - JS filename
	 * @param bool   $chachable
	 */
	protected function printJs($src, $chachable = false): void {

        Tool::printJs($src, $chachable);
	}


	/**
	 * Print link to JS file
	 * @param string $module    module name
	 * @param string $src       JS filename
	 * @param bool   $chachable
     * @throws \Exception
	 */
	protected function printJsModule($module, $src, $chachable = false): void {

		$src_mod = $this->getModuleLoc($module);
        Tool::printJs($src_mod . $src, $chachable);
	}


    /**
     * Link to JS file
     * @param string $module module name
     * @param string $src    JS filename
     * @param bool   $chachable
     * @return string
     * @throws Exception
     */
	protected function getJsModule(string $module, string $src, bool $chachable = false): string {

        $src_mod = $this->getModuleLoc($module);
        return Tool::getJs($src_mod . $src, $chachable);
	}


    /**
     * Link to JS file
     * @param string $src JS filename
     * @param bool   $chachable
     * @return string
     */
	protected function getJs(string $src, bool $chachable = false): string {

        return Tool::getJs($src, $chachable);
	}


    /**
     * @param string $src
     * @return string
     */
	protected function getCss(string $src): string {

        return Tool::getCss($src);
	}


    /**
     * @param string          $message
     * @param array|Exception $data
     * @return bool
     */
    protected function sendErrorMessage($message, $data = []) {

        $this->log->error($message, $data);

        $admin_email = $this->getSetting('admin_email');

        if (empty($admin_email)) {
            return false;
        }

        $cabinet_name = ! empty($this->config->system) ? $this->config->system->name : 'Без названия';
        $cabinet_host = ! empty($this->config->system) ? $this->config->system->host : '';
        $protocol     = ! empty($this->config->system) && $this->config->system->https ? 'https' : 'http';


        $data_msg = '';

        if ($data) {
            if ($data instanceof Exception) {
                $data_msg .= $data->getMessage() . "<br>";
                $data_msg .= '<b>' . $data->getFile() . ': ' . $data->getLine() . "</b><br><br>";
                $data_msg .= '<pre>' . $data->getTraceAsString() . '</pre>';

            } else {
                $data_msg = '<pre>' . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . '</pre>';
            }
        }

        $error_date = date('d.m.Y H:i:s');

        $body = "
            Ошибка в системе <a href=\"{$protocol}://{$cabinet_host}\">{$cabinet_host}</a><br><br>
            
            <small style=\"color:#777\">{$error_date}</small><br>
            <b>{$message}</b><br><br>        
            
            {$data_msg}
        ";


        $this->modAdmin->createEmail()
            ->to($admin_email)
            ->subject($cabinet_name . ': Ошибка')
            ->body($body)
            ->send(true);

        return true;
    }
}


/**
 * Class stdObject
 */
class stdObject {

    /**
     * @param string $method
     * @param array  $arguments
     * @return bool
     */
    public function __call($method, $arguments) {
        return false;
    }
}