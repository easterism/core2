<?php

require_once __DIR__ . '/classes/Common.php';
require_once __DIR__ . '/classes/Image.php';
require_once __DIR__ . '/classes/Validator/IsFloat.php';
require_once __DIR__ . '/classes/Validator/IsInt.php';

use Laminas\Session\Container as SessionContainer;
use Laminas\Validator\EmailAddress as ValidateEmailAddress;
use Laminas\Validator\Hostname as ValidateHostname;
use Core2\Validator\IsFloat;
use Core2\Validator\IsInt;
use Aws\S3\S3Client;

/**
 * Class ajaxFunc
 */
class ajaxFunc extends Common {

    /**
     * A prefix for all ajax functions to aid automatic xajax registration
     */
	protected $error = array();

    /**
     * @var xajaxResponse
     */
    protected     $response;
    protected     $script;
    protected     $userId;
    private       $orderFields    = [];
    private       $last_insert_id = 0;
    private       $refid          = 0;
    private array $saved_files    = [];
    private array $data           = [];


    /**
     * ajaxFunc constructor.
     * @param xajaxResponse $res
     */
    public function __construct (xajaxResponse $res) {
	    $this->response = $res;
    	parent::__construct();
    }


    /**
     * Установка данных которые пришли из формы
     * @param array $data
     * @return void
     */
    public function setData(array $data): void {
        $this->data = $data;
    }


    /**
     * Получение id/названия формы
     * @return string
     */
    public function getFormId(): string {
        return $this->data['class_id'] ?? '';
    }


    /**
     * Получение контролов, которые пришли с формы
     * @return array
     */
    public function getControls(): array {
        return $this->data['control'] ?? [];
    }


    /**
     * Получение кастомных контролов, которые пришли с формы
     * @return array
     */
    public function getControlsCustom(): array {

        $result = [];

        foreach ($this->data as $field_name => $field_value) {
            if ( ! in_array($field_name, ['control', 'class_id', 'class_refid'])) {
                $result[$field_name] = $field_value;
            }
        }

        return $result;
    }


    /**
     * Получение id сохраняемого объекта
     * @return int|null
     */
    public function getObjectId():? int {

        $form_id = $this->getFormId();

        if (empty($form_id)) {
            return null;
        }

        return (int)$this->getSessFormField($form_id, 'refid');
    }


    /**
     * установка id формы
     * используется для поиска в сессии
     *
     * @param int $id
     * @return void
     */
    public function setRefId(int $id)
    {
        $this->refid = $id;
    }


    /**
     * Сохранение данных формы
     * @param array $data
     * @param array $fields
     * @return object
     */
    public function axSave($data, $fields = array()) {
        $this->error = array();

        if ($this->ajaxValidate($data, $fields)) {
            return $this->response;
        }
        if ( ! $this->saveData($data)) {
            return $this->response;
        }
        $this->done($data);
        return $this->response;
    }

    
    /**
     * Validate function
     * @param array $data
     * @param array $fields
     * @return bool
     */
	protected function ajaxValidate($data, $fields) {

		$order_fields = $this->getSessForm($data['class_id']);

        if ( ! isset($order_fields['mainTableId'])) {
            $msg = $this->translate->tr('Ошибка сохранения. Пожалуйста, обратитесь к администратору');
            $this->response->script("CoreUI.notice.create('$msg', 'danger');");
            return true;
        }

		$control  = $data['control']; //данные полей формы
		$script   = "for(var i = 0; i < document.getElementById('{$order_fields['mainTableId']}_mainform').elements.length; i++){document.getElementById('{$order_fields['mainTableId']}_mainform').elements[i].classList.remove('reqField')};";
		$req      = array();
		$email    = array();
		$date     = array();
        $datetime = array();
		$float    = array();
		$int      = array();
		$host     = array();
		$phone    = array();
		$uri    = array();

		foreach ($control as $field => $val) {
			if (!is_array($val)) {
				$control[$field] = is_string($val) || is_numeric($val) ? trim((string)$val) : "";

				if (isset($control[$field . "%re"]) && $val !== $control[$field . "%re"]) {
					$script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "2').className='reqField';";
					$this->error[] = "- {$this->translate->tr('Пароль не совпадает.')}<br/>";
				}
				else if (isset($control[$field . "%tru"]) && $val > $control[$field . "%tru"]) {
					$script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "%tru_day').className='reqField';";
					$script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "%tru_month').className='reqField';";
					$script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "%tru_year').className='reqField';";
					$this->error[] = "- {$this->translate->tr('Дата начала больше даты окончания.')}<br/>";
				}
				else if (substr($field, 0, 6) == 'files|' && $val) {
					$files = explode("|", trim($val, "|"));
					if (count($files)) {
						try {
						    $table_files = $this->db->quoteIdentifier(trim($order_fields['table']) . "_files");
							$this->db->fetchOne("SELECT 1 FROM {$table_files}");
						} catch (Zend_Db_Exception $e) {
							$this->error[] = $e->getMessage() . "<br/>";
						}
					}
				}
			}
		}

		foreach ($fields as $field => $val) {
            $params = explode(",", $val);

            if (in_array("req", $params) && ! array_key_exists($field, $control)) {
                $this->error[] = "- {$this->translate->tr('Ошибка сохранения. Обратитесь к администратору.')}<br/>";
                $this->sendErrorMessage("Ошибка сохранения формы. Нет обязательного поля: {$field}", [
                    'session_data' => $order_fields,
                    'data'         => $data,
                    'fields'       => $fields,
                ]);
                break;
            }

            if ( ! isset($control[$field])) {
			    continue;
            }

			if (in_array("req", $params) &&
                (is_null($control[$field]) ||
                $control[$field] === false ||
                $control[$field] === '' ||
                (is_array($control[$field]) && ! $control[$field]))
            ) {
				$req[] = $field;
			}
			if ($control[$field]) {
				if (in_array("email", $params)) {
					$email[] = $field;
				} elseif (in_array("date", $params)) {
					$date[] = $field;
				} elseif (in_array("datetime", $params)) {
                    $datetime[] = $field;
				} elseif (in_array("float", $params)) {
					$float[] = $field;
				} elseif (in_array("int", $params)) {
					$int[] = $field;
				} elseif (in_array("host", $params)) {
					$host[] = $field;
				} elseif (in_array("uri", $params)) {
					$uri[] = $field;
				} elseif (in_array("phone", $params)) {
					$phone[] = $field;
				}
				
				if (in_array("md5", $params)) {
					$script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "').value = '" . $control[$field] . "';";
				}
			}
		}
		if (count($req)) {
			foreach ($req as $val) {
				$script .= "document.getElementById('" . $order_fields['mainTableId'] . $val . "').classList.add('reqField');";
			}
			$this->error[] = "- {$this->translate->tr('Пожалуйста, заполните обязательные поля.')}<br/>";
		}
		
		if (count($email)) {
			$validator = new ValidateEmailAddress();
			foreach ($email as $field) {
                if ( ! $validator->isValid($control[$field]) &&
                     ! preg_match('/^((([0-9A-Za-z]{1}[-0-9A-z\.]{1,}[0-9A-Za-z]{1})|([0-9А-Яа-я]{1}[-0-9А-я\.]{1,}[0-9А-Яа-я]{1}))@([-0-9A-Za-zА-Яа-я]{1,}\.){1,2}[-A-Za-zрфбел]{2,})$/u', $control[$field])
                ) {
				    // email is invalid; print the reasons
				    foreach ($validator->getMessages() as $message) {
				        $this->error[] = "- $message";
				    }
				    $script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "').classList.add('reqField');";
				}
			}
		}
		
		if (count($float)) {
			$validator = new IsFloat();
			foreach ($float as $field) {
				if (!$validator->isValid($control[$field])) {
				    foreach ($validator->getMessages() as $message) {
				        $this->error[] = "- $message";
				    }
				    $script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "').classList.add('reqField');";
				}
			}
		}

		/*if (count($date)) {
			require_once("Zend/Validate/Date.php");
			$validator = new Zend_Validate_Date();
			foreach ($date as $field) {
				if ( ! $validator->isValid($control[$field])) {
				    foreach ($validator->getMessages() as $message) {
				        $this->error[] = "- $message";
				    }
				    $script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "').className='reqField';";
				}
			}
		}

		if (count($datetime)) {
			foreach ($datetime as $field) {
				if ( ! preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}(|:{1}\d{2}))$/', $control[$field])) {
                    $this->error[] = "- Неверный формат даты";
				    $script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "').className='reqField';";
				} else {
                    list($year, $month, $day) = sscanf($control[$field], '%d-%d-%d');
                    if ( ! checkdate($month, $day, $year)) {
                        $this->error[] = "- Некорректная дата";
                        $script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "').className='reqField';";
                    }
                }
			}
		}*/
		
		if (count($int)) {
			$validator = new IsInt();
			foreach ($int as $field) {
				if (!$validator->isValid($control[$field])) {
				    foreach ($validator->getMessages() as $message) {
				        $this->error[] = "- $message";
				    }
				    $script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "').classList.add('reqField');";
				}
			}
		}
		
		// if (count($phone)) {
		//    $pattern = '/((?!:\A|\s)(?!(\d{1,6}\s+\D)|((\d{1,2}\s+){2,2}))(((\+\d{1,3})|(\(\+\d{1,3}\)))\s*)?((\d{1,6})|(\(\d{1,6}\)))\/?(([ -.]?)\d{1,5}){1,5}((\s*(#|x|(ext))\.?\s*)\d{1,5})?(?!:(\Z|\w|\b\s)))/';
		//    foreach ($phone as $field) {
		//        //TODO do this
		//    }
		// }
		
		if (count($host)) {
			$validator = new ValidateHostname();
			$validator->setMessage('Недопустимый тип данных, значение должно быть строкой', ValidateHostname::INVALID);
			$validator->setMessage("Значение '%value%' выглядит как IP-адрес, но IP-адреса не разрешены", ValidateHostname::IP_ADDRESS_NOT_ALLOWED);
			$validator->setMessage("Значение '%value%' выглядит как DNS имя хоста, но оно не дожно быть из списка доменов верхнего уровня", ValidateHostname::UNKNOWN_TLD);
			$validator->setMessage("Значение '%value%' выглядит как DNS имя хоста, но знак '-' находится в недопустимом месте", ValidateHostname::INVALID_DASH);
			$validator->setMessage("Значение '%value%' выглядит как DNS имя хоста, но оно не соответствует шаблону для доменных имен верхнего уровня '%tld%'", ValidateHostname::INVALID_HOSTNAME_SCHEMA);
			$validator->setMessage("Значение '%value%' выглядит как DNS имя хоста, но не удаётся извлечь домен верхнего уровня", ValidateHostname::UNDECIPHERABLE_TLD);
			$validator->setMessage("Значение '%value%' не соответствует ожидаемой структуре для DNS имени хоста", ValidateHostname::INVALID_HOSTNAME);
			$validator->setMessage("Значение '%value%' является недопустимым локальным сетевым адресом", ValidateHostname::INVALID_LOCAL_NAME);
			$validator->setMessage("Значение '%value%' выглядит как локальный сетевой адрес, но локальные сетевые адреса не разрешены", ValidateHostname::LOCAL_NAME_NOT_ALLOWED);
			$validator->setMessage("Значение '%value%' выглядит как DNS имя хоста, но указанное значение не может быть преобразованно в допустимый для DNS набор символов", ValidateHostname::CANNOT_DECODE_PUNYCODE);
			
			foreach ($host as $field) {
				if (!$validator->isValid($control[$field])) {
				    foreach ($validator->getMessages() as $message) {
				        $this->error[] = "- $message";
				    }
				    $script .= "document.getElementById('" . $order_fields['mainTableId'] . $field . "').classList.add('reqField');";
				}
			}
		}

		
		$this->script = $script;
		if (count($this->error)) {
			$this->displayError($data);
			$this->response->script($script);
			return true;
		} else {
			return false;
		}
	}


	/**
	 * Отображение ошибок для xajax запросов
	 * @param array $data
	 */
	protected function displayError($data) {
        $mainTableId = $this->getSessFormField($data['class_id'], 'mainTableId');
        if (!$mainTableId) {
            //нужно для случая, когда форма генерится не стандартным классом
            //тогда id элемента для вывода ошибок можно задать вручную
            $mainTableId = $data['class_id'];
        }

    	$this->response->assign("{$mainTableId}_error", "innerHTML",     implode("<br/>", $this->error));
        $this->response->assign("{$mainTableId}_error", "style.display", 'block');
        $this->response->script("toAnchor('{$mainTableId}_error')");
        $this->response->script("animatedElement('{$mainTableId}_error', 'headShake')");
    }


	/**
	 * Принудительная установка значения служебного поля формы
	 * @param string $form_id - id формы
	 * @param string $key - имя поля
	 * @param mixed  $value
	 */
	protected function setSessFormField($form_id, $key, $value) {
		$this->getSessForm($form_id);
		$this->orderFields[$key] = $value;
	}


	/**
	 * Получает значение служебного поля формы
	 * @param string $form_id
	 * @param string $key
	 * @return mixed
	 */
	protected function getSessFormField($form_id, $key) {

		$this->getSessForm($form_id);
        return isset($this->orderFields[$key]) ? $this->orderFields[$key] : null;
	}


	/**
	 * Получает значение служебного поля формы
	 * @param string $field_name
	 * @return mixed
	 */
	protected function getFormField(string $field_name): mixed {

        $form_id = $this->getFormId();

		$this->getSessForm($form_id);

        return $this->orderFields[$field_name] ?? null;
	}


    /**
     * Получение ответа с ошибкой для отправки его на форму пользователю
     * @param string $error_text
     * @return xajaxResponse
     */
    protected function getErrorResponse(string $error_text): xajaxResponse {

        $this->error[] = $error_text;
        $this->displayError($this->data);
        return $this->response;
    }


    /**
     * Добавление js скрипта, который надо выполнить, на страницу пользователя
     * @param string $script_text
     * @return void
     */
    protected function addScript(string $script_text): void {

        $this->response->script($script_text);
    }


    /**
     * Получение ответа на страницу пользователю
     * @return xajaxResponse
     */
    protected function getResponse(): xajaxResponse {

        $this->done($this->data);
        return $this->response;
    }


    /**
     * Получение списка только что загруженных файлов
     * @param string $field_name
     * @return array
     * @throws Exception
     */
    protected function getFilesUpload(string $field_name): array {

        $result = [];

        if ( ! empty($this->data['control']["files|{$field_name}"])) {
            $files = explode("|", $this->data['control']["files|{$field_name}"]);

            foreach ($files as $file) {
                if ( ! $file) {
                    continue;
                }

                $file_explode = explode('###', $file);

                $sid        = SessionContainer::getDefaultManager()->getId();
                $upload_dir = "{$this->config->temp}/core_sessions/{$sid}";
                $thumb_dir  = "{$upload_dir}/thumbnail";


                $file_path = "{$upload_dir}/{$file_explode[0]}";

                if ( ! file_exists($file_path)) {
                    throw new Exception($this->_("Файл %s не найден", [$file_explode[3]]));
                }

                if (filesize($file_path) !== (int)$file_explode[1]) {
                    throw new Exception($this->_("Что-то пошло не так. Размер файла %s не совпадает", [$file_explode[3]]));
                }

                $file_path_thumb = "{$thumb_dir}/{$file_explode[0]}";
                $thumb_path      = file_exists($file_path_thumb)
                    ? $file_path_thumb
                    : null;

                $result[] = [
                    'filename'   => $file_explode[3],
                    'size'       => $file_explode[1],
                    'mimetype'   => $file_explode[2],
                    'filepath'   => $file_path,
                    'thumb_path' => $thumb_path,
                ];
            }
        }

        return $result;
    }


    /**
     * Получение списка id файлов, которые пользователь хочет удалить
     * @param string $field_name
     * @return array
     */
    protected function getFilesDelete(string $field_name): array {

        $result = [];

        if ( ! empty($this->data['control']["filesdel|{$field_name}"])) {
            $files = explode(",", $this->data['control']["filesdel|{$field_name}"]);

            foreach ($files as $file_id) {
                $file_id = (int)$file_id;
                if ($file_id) {
                    $result[] = $file_id;
                }
            }
        }

        return $result;
    }


	/**
	 * Сохранение данных формы
	 * @param array     $data
	 * @param bool|true $inTrans
	 * @return int|string
	 * @throws Exception
	 */
	protected function saveData(array $data, bool $inTrans = true) {

		if ( ! $inTrans) {
		    $this->db->beginTransaction();
        }

		try {
            if (empty($data['class_id'])) {
                throw new Exception("Form error", 500);
            }

            $order_fields = $this->getSessForm($data['class_id']);

			if (count($this->error)) {
				throw new Exception('');
			}

			$authNamespace = new SessionContainer('Auth');
			$control       = array();
			$fileFlag      = array();
			$fileFlagDel   = array();
			$table         = isset($order_fields['table']) ? trim($order_fields['table']) : '';

			if ( ! $table) {
			    throw new Exception("Ошибка обработки таблицы", 500);
            }

            $table_quoted = $this->db->quoteIdentifier($order_fields['table']);
			$explain      = $this->db->fetchAll("EXPLAIN {$table_quoted}");

			if ( ! $explain || ! is_array($explain)) {
			    throw new Exception("Ошибка обработки таблицы", 500);
            }


            $data['control'] = $this->clearData($data['control'], ['trim']);

            foreach ($data['control'] as $key => $value) {
				if ( ! is_array($value)) $value = trim((string)$value);
				if (substr($key, -3) == '%re') continue;
				if (substr($key, -4) == '%tru') continue;
				if (substr($key, 0, 9) == 'filesdel|') {
					$fileFlagDel[substr($key, 9)] = $value;
					continue;
				}
				if (strpos($key, 'files|') === 0) {
                    $field_id = substr($key, 6);
					$fileFlag[$field_id] = array(
                        'data' => $value
                    );

                    if (isset($order_fields[$field_id.'|maxWidth'])) {
                        $fileFlag[$field_id]['max_width'] = $order_fields[$field_id.'|maxWidth'];
                    }
                    if (isset($order_fields[$field_id.'|maxHeight'])) {
                        $fileFlag[$field_id]['max_height'] = $order_fields[$field_id.'|maxHeight'];
                    }
                    if (isset($order_fields[$field_id.'|check_width'])) {
                        $fileFlag[$field_id]['check_width'] = $order_fields[$field_id.'|check_width'];
                    }
                    if (isset($order_fields[$field_id.'|check_height'])) {
                        $fileFlag[$field_id]['check_height'] = $order_fields[$field_id.'|check_height'];
                    }
					continue;
				}

				if ($value !== '0' && $value !== 0 && $value !== 0.0 && empty($value)) {
					$data['control'][$key] = new Zend_Db_Expr('NULL');
				} elseif (is_array($value)) {
					$data['control'][$key] = implode(",", $value);
				}
				/*else {
					if (!is_object($value) && !is_array(@unserialize((string)$value))) {
						$data['control'][$key] = htmlspecialchars($value);
					}
				}*/
				$control[$key] = $data['control'][$key];
				if (isset($data['control'][$key . '%tru'])) {
					$is_tru = false;
					foreach ($explain as $va) {
						if ($va['Field'] == $key . '_tru') {
							$control[$key . '_tru'] = $data['control'][$key . '%tru'] ? $data['control'][$key . '%tru'] : new Zend_Db_Expr('NULL');
							$is_tru = true;
							break;
						}
					}
					if (!$is_tru) {
						$control[$key] .= ' - ' . $data['control'][$key . '%tru'];
					}
				}
			}
            foreach ($explain as $value) {
                if ($value['Field'] == 'lastuser') {
                    $control['lastuser'] = (int) $authNamespace->ID;
                    if ($control['lastuser'] == -1) $control['lastuser'] = new Zend_Db_Expr('NULL');
                }
				if ($value['Field'] == 'author' && !$order_fields['refid'] && empty($control['author'])) {
					$control['author'] = $authNamespace->NAME;
				}
            }

			if (!$order_fields['refid']) {
				$this->db->insert($table, $control);
				$last_insert_id = $this->db->lastInsertId($table);
				if ($fileFlag) {
					$this->saveFile($table, $last_insert_id, $fileFlag);
				}
			} else {
				// CHECK IF THE RECORD WAS CHANGED
				$this->checkTheSame($table, $data);

                $last_insert_id = $order_fields['refid'];
				//Проверка доступа
				if ($this->checkAcl($order_fields['resId'], 'edit_owner') && !$this->checkAcl($order_fields['resId'], 'edit_all')) {
				    $key_name = $this->db->quoteIdentifier($order_fields['keyField']);
					$res = $this->db->fetchRow("
                        SELECT * 
                        FROM {$table_quoted} 
                        WHERE {$key_name} = ? 
                        LIMIT 1
                    ", $last_insert_id);
					if (isset($res['author']) && $authNamespace->NAME != $res['author']) {
						throw new Exception($this->translate->tr('Вам разрешено редактировать только собственные данные.'));
					}
				}

                if ( ! empty($control)) {
                    $where = $this->db->quoteInto($order_fields['keyField'] . " = ?", $last_insert_id);
                    $this->db->update($table, $control, $where);
                }

				if ($fileFlag) {
					if ($fileFlagDel) {
						foreach ($fileFlagDel as $value) {
							$value = explode(",", $value);
							$ids = array();
							foreach ($value as $inid) {
								$inid = (int)$inid;
								if ($inid) $ids[] = $inid;
							}
							if ( ! empty($ids)) {
                                $table_name = $this->db->quoteIdentifier("{$table}_files");
                                $where = $this->db->quoteInto('id IN(?)', $ids);
                                $this->db->query("
                                    DELETE FROM {$table_name} 
                                    WHERE refid = ? 
                                      AND {$where}
                                ", $last_insert_id);
                            }
						}
					}
					$this->saveFile($table, $last_insert_id, $fileFlag);
				}
			}

            if ( ! $inTrans) {
                $this->db->commit();
            }

            $this->removeSavedFiles();
		}
		catch (Exception $e) {
			if (!$inTrans) {
				$this->db->rollback();
			} else {
				throw $e;
			}
			$msg = $e->getMessage();
			if ($msg) {
				$this->error[] = $msg;
			}
			$this->displayError($data);
			return 0;
		}

        $this->last_insert_id = $last_insert_id;

		return $last_insert_id;
	}


    /**
     * Сохранение данных формы через модель
     * @param Zend_Db_Table_Abstract $model
     * @param array                  $data
     * @param bool|true              $inTrans
     * @return Zend_Db_Table_Row_Abstract|null
     * @throws Zend_Db_Table_Exception
     */
    protected function saveDataModel(Zend_Db_Table_Abstract $model, array $data, bool $inTrans = true):? \Zend_Db_Table_Row_Abstract {

        if ( ! $inTrans) {
            $this->db->beginTransaction();
        }

        try {
            $order_fields = $this->getSessForm($data['class_id']);

            if (count($this->error)) {
                throw new Exception("Form error", 500);
            }

            $authNamespace = new SessionContainer('Auth');
            $control       = [];
            $fileFlag      = [];
            $fileFlagDel   = [];

            $table = $model->info()['name'];

            if ( ! $table) {
                throw new Exception("Ошибка обработки таблицы", 500);
            }

            $table_quoted = $this->db->quoteIdentifier($table);
            $explain      = $this->db->fetchAll("EXPLAIN {$table_quoted}");

            if ( ! $explain || ! is_array($explain)) {
                throw new Exception("Ошибка обработки таблицы", 500);
            }


            foreach ($data['control'] as $key => $value) {

                if ( ! is_array($value)) $value = trim((string)$value);
                if (substr($key, -3) == '%re') continue;
                if (substr($key, -4) == '%tru') continue;
                if (substr($key, 0, 9) == 'filesdel|') {
                    $fileFlagDel[substr($key, 9)] = $value;
                    continue;
                }
                if (strpos($key, 'files|') === 0) {
                    $field_id            = substr($key, 6);
                    $fileFlag[$field_id] = [
                        'data' => $value,
                    ];

                    if (isset($order_fields[$field_id.'|maxWidth'])) {
                        $fileFlag[$field_id]['max_width'] = $order_fields[$field_id.'|maxWidth'];
                    }
                    if (isset($order_fields[$field_id.'|maxHeight'])) {
                        $fileFlag[$field_id]['max_height'] = $order_fields[$field_id.'|maxHeight'];
                    }
                    if (isset($order_fields[$field_id.'|check_width'])) {
                        $fileFlag[$field_id]['check_width'] = $order_fields[$field_id.'|check_width'];
                    }
                    if (isset($order_fields[$field_id.'|check_height'])) {
                        $fileFlag[$field_id]['check_height'] = $order_fields[$field_id.'|check_height'];
                    }
                    continue;
                }


                if ($value !== '0' && $value !== 0 && $value !== 0.0 && empty($value)) {
                    $data['control'][$key] = null;
                } elseif (is_array($value)) {
                    $data['control'][$key] = implode(",", $value);
                }


                $control[$key] = $data['control'][$key];
                if (isset($data['control'][$key . '%tru'])) {
                    $is_tru = false;
                    foreach ($explain as $va) {
                        if ($va['Field'] == $key . '_tru') {
                            $control[$key . '_tru'] = $data['control'][$key . '%tru'] ?: new Zend_Db_Expr('NULL');
                            $is_tru = true;
                            break;
                        }
                    }
                    if (!$is_tru) {
                        $control[$key] .= ' - ' . $data['control'][$key . '%tru'];
                    }
                }
            }

            foreach ($explain as $value) {
                if ($value['Field'] == 'lastuser') {
                    $control['lastuser'] = (int) $authNamespace->ID;
                    if ($control['lastuser'] == -1) $control['lastuser'] = new Zend_Db_Expr('NULL');
                }
                if ($value['Field'] == 'author' && !$order_fields['refid'] && empty($control['author'])) {
                    $control['author'] = $authNamespace->NAME;
                }
            }

            if ( ! $order_fields['refid']) {
                $row = $model->createRow($control);

                $last_insert_id = $row->save();

                if ($fileFlag) {
                    $this->saveFile($table, $last_insert_id, $fileFlag);
                }

            } else {
                // CHECK IF THE RECORD WAS CHANGED
                $this->checkTheSame($table, $data);

                $last_insert_id = $order_fields['refid'];
                $key_name       = $this->db->quoteIdentifier($order_fields['keyField']);

                $row = $model->fetchRow(
                    $model->select($last_insert_id)->where("{$key_name} = ?", $last_insert_id)
                );


                //Проверка доступа
                if ($this->checkAcl($order_fields['resId'], 'edit_owner') &&
                    ! $this->checkAcl($order_fields['resId'], 'edit_all') &&
                    $row &&
                    isset($row?->author) &&
                    $authNamespace->NAME != $row->author
                ) {
                    throw new Exception($this->translate->tr('Вам разрешено редактировать только собственные данные.'));
                }


                if ($row && ! empty($control)) {
                    $row->setFromArray($control);
                    $row->save();
                }

                if ($fileFlag) {
                    if ($fileFlagDel) {
                        foreach ($fileFlagDel as $value) {
                            $value = explode(",", $value);
                            $ids   = [];

                            foreach ($value as $inid) {
                                $inid = (int)$inid;
                                if ($inid) $ids[] = $inid;
                            }

                            if ( ! empty($ids)) {
                                $table_name = $this->db->quoteIdentifier("{$table}_files");
                                $where = $this->db->quoteInto('id IN(?)', $ids);
                                $this->db->query("
                                    DELETE FROM {$table_name}
                                    WHERE refid = ?
                                      AND {$where}
                                ", $last_insert_id);
                            }
                        }
                    }
                    $this->saveFile($table, $last_insert_id, $fileFlag);
                }
            }

            if ( ! $inTrans) {
                $this->db->commit();
            }

            $this->removeSavedFiles();

        } catch (Exception $e) {
            if ( ! $inTrans) {
                $this->db->rollback();
            } else {
                throw $e;
            }

            $msg = $e->getMessage();
            if ($msg) {
                $this->error[] = $msg;
            }

            $this->displayError($data);
            return null;
        }

        $this->last_insert_id = $last_insert_id;

        return $row;
    }


	/**
	 * Проверка одновременного редактирования
	 * @param string $table - название таблицы
	 * @param array  $data
	 * @throws Exception
	 */
	protected function checkTheSame($table, $data) {
		$order_fields = $this->getSessForm($data['class_id']);
		$check = $this->db->fetchOne("SELECT 1 FROM core_controls WHERE tbl=? AND keyfield=? AND val=?",
			array($table, $order_fields['keyField'], $order_fields['refid'])
		);
		if ( ! $check) {
			throw new Exception($this->translate->tr('Кто-то редактировал эту запись одновременно с вами, но успел сохранить данные раньше вас. Ничего страшного, обновите страницу и проверьте, возможно этот кто-то сделал за вас работу :)'));
		} else {
			$this->db->query("DELETE FROM core_controls WHERE tbl=? AND keyfield=? AND val=?",
				array($table, $order_fields['keyField'], $order_fields['refid'])
			);
		}
	}


	/**
	 * выполняется последним
	 * отображает ошибки, если есть
	 * @param array $data
	 */
	protected function done($data) {
		if ($this->error) {
			$this->displayError($data);
			return;
		}
        $order_fields = $this->getSessForm($data['class_id']);
        if ( ! empty($order_fields['mainTableId'])) {
            $this->response->assign($order_fields['mainTableId'] . "_error", "style.display", 'none');
        }
        if ( ! empty($order_fields['back'])) {
			$this->response->script($this->script . "setTimeout(function () {load('{$order_fields['back']}')}, 0);");
		}
        if ( ! empty($order_fields['save_success'])) {
            $script  = "edit.saveSuccessParams.id = {$this->last_insert_id};";
            $script .= "{$order_fields['save_success']};";
            $script .= "edit.saveSuccessParams = {};";

			$this->response->script($script);
		}
        $this->clearSessForm($data['class_id']);
	}


    /**
     * Очистка данных
     * @param array $data
     * @param array $functions
     * @return array
     */
    protected function clearData(array $data, array $functions = ['trim', 'strip_tags']): array {

        foreach ($functions as $function) {
            foreach ($data as $key => $item) {
                if (is_string($item)) {
                    $data[$key] = $function($item);
                }
            }
        }

        return $data;
    }


    /**
     * Удаление загруженных файлов
     * @return void
     */
    private function removeSavedFiles(): void {

        foreach ($this->saved_files as $saved_file) {

            if (file_exists($saved_file)) {
                unlink($saved_file);
            }
        }

        $this->saved_files = [];
    }


    /**
     * Сохранение файлов их XFILES
     * @param string $table - таблица для сохранения
     * @param int    $last_insert_id
     * @param array  $file_controls
     * @return void
     * @throws Exception
     */
    private function saveFile($table, $last_insert_id, $file_controls) {

        $sid        = SessionContainer::getDefaultManager()->getId();
        $upload_dir = "{$this->config->temp}/core_sessions/{$sid}";
        $thumb_dir  = "{$upload_dir}/thumbnail";

        foreach ($file_controls as $field => $file_control) {

            $files = explode("|", $file_control['data']);

            foreach ($files as $file) {
                if ( ! $file) {
                    continue;
                }

                $file      = explode("###", $file);
                $file_path = $upload_dir . '/' . $file[0];

                if ( ! file_exists($file_path)) {
                    throw new Exception(sprintf($this->_("Файл %s не найден"), $file[3]));
                }

                $size = filesize($file_path);
                if ($size !== (int)$file[1]) {
                    throw new Exception(sprintf($this->_("Что-то пошло не так. Размер файла %s не совпадает"), $file[3]));
                }
                $content = file_get_contents($file_path);
                $hash    = md5_file($file_path);

                $file_path_thumb = "{$thumb_dir}/{$file[0]}";
                $thumb_content   = null;

                if (file_exists($file_path_thumb)) {
                    $thumb_content = file_get_contents($file_path_thumb);
                }


                if (( ! empty($file_control['check_width']) || ! empty($file_control['check_height'])) &&
                    strpos($file[2], 'image/') === 0
                ) {
                    $image_info = getimagesize($file_path);


                    if ( ! empty($file_control['check_width']) && ! empty($file_control['check_height'])) {
                        if ($file_control['check_width'] != $image_info[0] && $file_control['check_height'] != $image_info[1]) {
                            throw new Exception(sprintf(
                                $this->_("Размер изображения <b>\"%s\"</b> %sx%s, а должен быть %sx%s"),
                                $file[3],
                                $image_info[0],
                                $image_info[1],
                                $file_control['check_width'],
                                $file_control['check_height']
                            ));
                        }

                    } else {
                        if ( ! empty($file_control['check_width']) && $file_control['check_width'] != $image_info[0]) {
                            throw new Exception(sprintf(
                                $this->_("Высота изображения <b>\"%s\"</b> %spx, а должна быть %spx"),
                                $file[3],
                                $image_info[0],
                                $file_control['check_width']
                            ));
                        }

                        if ( ! empty($file_control['check_height']) && $file_control['check_height'] != $image_info[1]) {
                            throw new Exception(sprintf(
                                $this->_("Ширина изображения <b>\"%s\"</b> %spx, а должна быть %spx"),
                                $file[3],
                                $image_info[1],
                                $file_control['check_height']
                            ));
                        }
                    }
                }


                if (( ! empty($file_control['max_width']) || ! empty($file_control['max_height'])) &&
                    strpos($file[2], 'image/') === 0
                ) {
                    $image_info = getimagesize($file_path);

                    if ( ! empty($image_info)) {
                        $type       = explode("/", $file[2]);
                        $max_width  = null;
                        $max_height = null;

                        if ( ! empty($file_control['max_width']) &&
                            is_numeric($file_control['max_width']) &&
                            $file_control['max_width'] > 0
                        ) {
                            $max_width = $file_control['max_width'];
                        }

                        if ( ! empty($file_control['max_height']) &&
                            is_numeric($file_control['max_height']) &&
                            $file_control['max_height'] > 0
                        ) {
                            $max_height = $file_control['max_height'];
                        }


                        if ($max_width && $image_info[0] > $max_width ||
                            $max_height && $image_info[1] > $max_height
                        ) {
                            $image   = \WideImage\WideImage::loadFromString($content);
                            $content = $image->resize($max_width, $max_height)
                                ->asString($type[1]);

                            $hash = md5($content);
                            $size = strlen($content);
                        }
                    }
                }

                $key = null;
                //Check cloued storage
                if ($s3 = $this->config->s3) {
                    // S3 storage
                    try {
                        $client = new S3Client([
                            'region'                  => 'us-west-2',
                            'version'                 => 'latest',
                            'endpoint'                => $s3->host,
                            'credentials'             => [
                                'key'    => $s3->access_key,
                                'secret' => $s3->secret_key,
                            ],
                            // Set the S3 class to use objects.dreamhost.com/bucket
                            // instead of bucket.objects.dreamhost.com
                            'use_path_style_endpoint' => true,
                        ]);
                        //$listResponse = $client->listBuckets();
                        $key = "{$table}/{$last_insert_id}/{$hash}";
                        $client->putObject([
                            'Bucket' => $s3->bucket,
                            'Key'    => $key,
                            'Body'   => $content,
                        ]);
                        $key     = "S3|{$s3->bucket}|$key";
                        $content = null;

                    } catch (\Exception $e) {
                        $this->log->error('Ошибка загрузки файла в s3', $e);
                        throw new \Exception($e->getMessage());
                    }
                }
                //TODO add GCP here

                $this->db->insert($table . '_files', [
                    'refid'    => $last_insert_id,
                    'filename' => $file[3],
                    'filesize' => $size,
                    'hash'     => $hash,
                    'type'     => $file[2],
                    'content'  => $content,
                    'fieldid'  => $field,
                    'thumb'    => $thumb_content,
                    'storage'  => $key,
                ]);


                $this->saved_files[] = $file_path;
                $this->saved_files[] = $file_path_thumb;


                // Очищаем переменную и освобождаем память
                // Иначе возникает ошибка с переполнением памяти на большом количестве
                unset($content);
                gc_collect_cycles(); // Принудительный запуск сборщика мусора
            }
        }
    }


    /**
     * Получение служебных данных формы из сессии
     * @param string $id
     * @return array
     */
    public function getSessForm($id) : array {

        if (empty($this->orderFields)) {
            $sess_form = new SessionContainer('Form');
            if ( ! $sess_form || ! $id || empty($sess_form->$id)) {
                return [];
            }
            $all_forms         = $sess_form->$id;
            $key               = $this->refid . "_" . crc32($_SERVER['REQUEST_URI']);
            $this->orderFields = $all_forms[$key] ?? [];
        }
        return $this->orderFields;
    }

    /**
     * очистка данных формы после удачнго сохранения
     * @param $id
     * @return void
     */
    private function clearSessForm($id) : void {

        $sess_form = new SessionContainer('Form');
        if (!$sess_form || !$id || empty($sess_form->$id)) {
            return;
        }
        $all_forms = $sess_form->$id;
        $key   	= $this->refid . "_" . crc32($_SERVER['REQUEST_URI']);
        unset($all_forms[$key]);
        $sess_form->$id = $all_forms;
    }

}
