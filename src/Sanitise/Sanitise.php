<?php

declare(strict_types=1);

namespace Src\Sanitise;

use RuntimeException;
use Src\Exceptions\InvalidArgumentException;
use Src\Exceptions\UnauthorisedException;

/**
 * Sanitise.
 *
 * Validates and sanitizes form data with optional length constraints.
 *
 * Notes:
 * - Designed for modular use across various forms.
 * - Handles CSRF token validation, email format, password matching, and input sanitization.
 * - Collects validation errors in $errors (check getErrors()); throws only for a bad CSRF token.
 */
class Sanitise
{
    public array $errors = [];

    public array $cleanData = [];

    /**
     * @param array<string, mixed> $formData Input data to sanitize and validate
     * @param array{data: string[], min: int[], max: int[]}|null $dataLength Optional length constraints
     *
     * @throws InvalidArgumentException If formData is empty or dataLength is malformed
     */
    public function __construct(
        private array $formData,
        private ?array $dataLength = null,
        private ?array $optionalFields = null
    ) {
        if (empty($formData)) {
            throw new InvalidArgumentException('Form data cannot be empty');
        }

        // Validate dataLength structure
        if ($dataLength !== null) {
            if (
                !isset($dataLength['data'], $dataLength['min'], $dataLength['max']) ||
                count($dataLength['data']) !== count($dataLength['min']) ||
                count($dataLength['data']) !== count($dataLength['max'])
            ) {
                throw new InvalidArgumentException('Invalid dataLength structure');
            }
        }

        // Remove non-essential fields
        \unsetPostData  ($this->formData, ['submit', 'button']);

    }

    /**
     * Validates CSRF token against session token.
     *
     * @param string $sessionToken The expected CSRF token
     *
     * @return $this
     *
     * @throws RuntimeException If CSRF token is invalid or missing
     */
     protected function validateCsrfToken(): self
    {
        $sessionToken = $_SESSION['token'] ?? null;
        $postToken    = $this->formData['token'] ?? null;
        $headerToken  = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_SERVER['HTTP_X_XSRF_TOKEN'] ?? null;

        if (is_string($sessionToken) && $sessionToken !== '') {
            $valid = false;

            if (is_string($headerToken) && $headerToken !== '' && hash_equals($sessionToken, $headerToken)) {
                $valid = true;
            } elseif (is_string($postToken) && $postToken !== '' && hash_equals($sessionToken, $postToken)) {
                $valid = true;
            }

            if (!$valid) {
                throw new UnauthorisedException(
                    'We are not familiar with the nature of your activities.'
                );
            }
        } elseif (isset($this->formData['token']) || (is_string($headerToken) && $headerToken !== '')) {
            throw new UnauthorisedException(
                'We are not familiar with the nature of your activities.'
            );
        }

        return $this;
    }

    /**
     * Validates email format.
     *
     * @return $this
     */
    protected function validateEmail(): self
    {
        if (!empty($this->formData['email']) && !filter_var($this->formData['email'], FILTER_VALIDATE_EMAIL)) {
            $this->errors[] = 'Invalid email format';
        }

        return $this;
    }

    /**
     * Validates password and confirm_password match.
     *
     * @return $this
     */
    protected function validatePassword(): self
    {
        if (
            isset($this->formData['password'], $this->formData['confirm_password']) &&
            $this->formData['password'] !== $this->formData['confirm_password']
        ) {
            $this->errors[] = 'Passwords do not match';
        }

        return $this;
    }

    /**
     * Checks for empty required fields.
     *
     * @return $this
     */
        protected function checkEmpty(): self
    {
        // if key is submit  skip it
        if (isset($this->formData['submit'])) {
            unset($this->formData['submit']);
        }

        $autoExempt = array_merge(
            \Src\BotGuard::HONEYPOT_FIELDS,
            ['submit', 'button', 'token', 'g-recaptcha-response', 'grecaptcharesponse', 'siteKey', 'action']
        );
        $effectiveOptional = array_merge($this->optionalFields ?? [], $autoExempt);

        foreach ($this->formData as $key => $value) {
            if (in_array($key, $effectiveOptional, true)) {
                continue;
            }
            if (is_string($value) && ($value === '' || $value === 'select')) {
                $cleanKey = strtoupper(preg_replace('/[^A-Za-z0-9]/', ' ', (string) $key));
                $this->errors[] = "The $cleanKey field is required";
            }
        }

        return $this;
    }

    /**
     * Validates input lengths against constraints.
     *
     * @return $this
     */
    protected function checkLength(): self
    {
        if ($this->dataLength) {
            foreach ($this->dataLength['data'] as $index => $key) {
                if (!isset($this->formData[$key])) {
                    continue;
                }
                $value = $this->formData[$key];
                if (!is_string($value)) {
                    $this->errors[] = "Field $key must be a string";
                    continue;
                }
                $cleanKey = strtoupper(preg_replace('/[^A-Za-z0-9]/', ' ', (string) $key));
                if (strlen($value) < $this->dataLength['min'][$index]) {
                    $this->errors[] = "Field $cleanKey is below minimum length";
                } elseif (strlen($value) > $this->dataLength['max'][$index]) {
                    $this->errors[] = "Field $cleanKey exceeds maximum length";
                }
            }
        }

        return $this;
    }

    /**
     * Sanitizes form data based on field type.
     *
     * @return $this
     */
    protected function sanitizeData(): self
    {
        foreach ($this->formData as $key => $value) {
            $keyStr = (string) $key;
            $lowerKey = strtolower($keyStr);
            if ($key === 'password' || str_contains($lowerKey, 'password') || $key === 'pwd') {
                $this->cleanData[$key] = is_string($value) ? trim($value) : $value;
                continue;
            }

            if (
                is_string($value)
                && ($lowerKey === 'email' || str_ends_with($lowerKey, '_email') || str_ends_with($keyStr, 'Email'))
            ) {
                $this->cleanData[$key] = \Src\Utility::checkInputEmail($value);
                continue;
            }

            $this->cleanData[$key] = \checkInput($value);
        }

        return $this;
    }


    /**
     * Runs all validation and sanitization steps.
     *
     * @return $this
     */
    protected function runValidation(): self
    {
        $this->validateCsrfToken()
            ->validateEmail()
            ->validatePassword()
            ->checkEmpty()
            ->checkLength()
            ->sanitizeData();

        return $this;
    }

    /**
     * Returns sanitized data if no errors occurred.
     *
     * Validation problems do NOT throw: they are collected in $errors. Always check
     * getErrors() (or ->errors) after calling this — LoginUtility::setSanitisedData() does,
     * and turns them into a BadRequestException.
     *
     * @return array<string, mixed>
     *
     * @throws UnauthorisedException If a submitted CSRF token does not match the session
     */
    public function getCleanData(): array
    {

        $this->runValidation();

        return $this->cleanData;
    }

    /**
     * Returns validation errors.
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
