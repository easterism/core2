<?php

namespace Core2\Validator;

use Laminas\Validator\AbstractValidator;

/**
 * Проверка, что значение является числом с плавающей точкой.
 */
class IsFloat extends AbstractValidator
{
    public const NOT_FLOAT = 'notFloat';

    protected array $messageTemplates = [
        self::NOT_FLOAT => "Значение '%value%' не является числом с плавающей точкой",
    ];

    public function isValid(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return true;
        }

        if (!is_string($value)) {
            $this->setValue($value);
            $this->error(self::NOT_FLOAT);
            return false;
        }

        $value = trim($value);
        $this->setValue($value);

        if ($value === '' || !is_numeric($value)) {
            $this->error(self::NOT_FLOAT);
            return false;
        }

        return true;
    }
}
