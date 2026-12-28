<?php

namespace Core2\Validator;

use Laminas\Validator\AbstractValidator;

/**
 * Проверка, что значение является целым числом.
 */
class IsInt extends AbstractValidator
{
    public const NOT_INT = 'notInt';

    protected array $messageTemplates = [
        self::NOT_INT => "Значение '%value%' не является целым числом",
    ];

    public function isValid(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }

        if (!is_string($value)) {
            $this->setValue($value);
            $this->error(self::NOT_INT);
            return false;
        }

        $value = trim($value);
        $this->setValue($value);

        if ($value === '' || !preg_match('/^[+-]?\d+$/', $value)) {
            $this->error(self::NOT_INT);
            return false;
        }

        return true;
    }
}
