<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Members;

use DateTimeImmutable;
use DateTimeZone;
use Scumi\Vereinsflieger\ApiException;
use Scumi\Vereinsflieger\Failure;
use SensitiveParameter;
use stdClass;
use UnexpectedValueException;

final readonly class Member
{
    /**
     * @param array<string, mixed> $fields
     * @param array<int|string, array{label: string, value: mixed}> $customProperties
     */
    private function __construct(
        private int $uid,
        private ?string $memberNumber,
        private array $fields,
        private array $customProperties,
        private string $statusField,
    ) {
    }

    /** @internal */
    public static function fromResponse(
        #[SensitiveParameter] stdClass $row,
        string $operation = 'member-list',
        string $statusField = 'memberstatus',
    ): self {
        $fields = self::asArrays($row);
        $uid = $fields['uid'] ?? null;
        if (is_string($uid) && (string) (int) $uid === ltrim($uid, '0')) {
            $uid = (int) $uid;
        }

        $memberNumber = $fields['memberid'] ?? null;
        if (!is_int($uid) || $uid < 1
            || ($memberNumber !== null && !is_int($memberNumber) && !is_string($memberNumber))
        ) {
            throw new ApiException(Failure::MalformedResponse, $operation);
        }

        if (isset($fields[$statusField]) && !is_string($fields[$statusField])) {
            throw new ApiException(Failure::MalformedResponse, $operation);
        }

        $properties = [];
        foreach ($fields as $key => $property) {
            if (preg_match('/^prop([0-9]+)$/D', (string) $key, $matches) !== 1) {
                continue;
            }

            if (!is_array($property) || !is_string($property['name'] ?? null) || !array_key_exists('value', $property)) {
                throw new ApiException(Failure::MalformedResponse, $operation);
            }

            $properties[$matches[1]] = ['label' => $property['name'], 'value' => $property['value']];
        }

        return new self($uid, $memberNumber === null ? null : (string) $memberNumber, $fields, $properties, $statusField);
    }

    public function uid(): int
    {
        return $this->uid;
    }

    public function memberNumber(): ?string
    {
        return $this->memberNumber;
    }

    public function firstName(): ?string
    {
        return $this->text('firstname');
    }

    public function lastName(): ?string
    {
        return $this->text('lastname');
    }

    public function fullName(bool $reverse = false): ?string
    {
        $firstName = trim($this->firstName() ?? '');
        $lastName = trim($this->lastName() ?? '');
        if ($reverse && $firstName !== '' && $lastName !== '') {
            return $lastName . ', ' . $firstName;
        }

        $name = trim($firstName . ' ' . $lastName);

        return $name === '' ? null : $name;
    }

    public function status(): ?string
    {
        // Members serialized before 0.3.0 use the roster status field.
        return $this->fields[$this->statusField ?? 'memberstatus'] ?? null;
    }

    public function title(): ?string
    {
        return $this->text('title');
    }

    public function nickname(): ?string
    {
        return $this->text('nickname');
    }

    public function email(): ?string
    {
        return $this->text('email');
    }

    public function homePhone(): ?string
    {
        return $this->text('homenumber');
    }

    public function mobilePhone(): ?string
    {
        return $this->text('mobilenumber');
    }

    public function workPhone(): ?string
    {
        return $this->text('phonenumber');
    }

    public function street(): ?string
    {
        return $this->text('street');
    }

    public function postalCode(): ?string
    {
        return $this->text('zipcode');
    }

    public function town(): ?string
    {
        return $this->text('town');
    }

    public function country(): ?string
    {
        return $this->text('country');
    }

    public function birthDate(): ?string
    {
        return $this->text('birthday');
    }

    public function ageOn(?DateTimeImmutable $date = null): ?int
    {
        $birthday = $this->memberDate('birthday');
        if ($birthday === null) {
            return null;
        }

        $day = self::calendarDate($date);

        return $day < $birthday ? null : $birthday->diff($day)->y;
    }

    public function memberBegin(): ?string
    {
        return $this->text('memberbegin');
    }

    public function memberEnd(): ?string
    {
        return $this->text('memberend');
    }

    public function yearsOfMembershipOn(?DateTimeImmutable $date = null): ?int
    {
        $begin = $this->memberDate('memberbegin');
        if ($begin === null) {
            return null;
        }

        $day = self::calendarDate($date);
        $end = $this->memberDate('memberend');
        if ($end !== null) {
            if ($end < $begin) {
                throw new UnexpectedValueException('The member end date is before the start date.');
            }
            $day = min($day, $end);
        }

        return $day < $begin ? null : $begin->diff($day)->y;
    }

    /** @return list<string>|null */
    public function roles(): ?array
    {
        return $this->textList('roles');
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles() ?? [], true);
    }

    /** @return list<string>|null */
    public function sectors(): ?array
    {
        return $this->textList('sector');
    }

    public function belongsToSector(string $sector): bool
    {
        return in_array($sector, $this->sectors() ?? [], true);
    }

    /** @return list<string>|null */
    public function functions(): ?array
    {
        return $this->textList('functions');
    }

    public function hasFunction(string $function): bool
    {
        return in_array($function, $this->functions() ?? [], true);
    }

    /** @return list<string>|null */
    public function educations(): ?array
    {
        return $this->textList('educations');
    }

    public function hasEducation(string $education): bool
    {
        return in_array($education, $this->educations() ?? [], true);
    }

    /** @return array<int|string, array{label: string, value: mixed}> */
    public function customProperties(): array
    {
        return $this->customProperties;
    }

    public function customProperty(string $label): mixed
    {
        return $this->findCustomProperty($label)['value'] ?? null;
    }

    public function hasCustomProperty(string $label): bool
    {
        return $this->findCustomProperty($label) !== null;
    }

    /** @return array<string, mixed> */
    public function fields(): array
    {
        return $this->fields;
    }

    /** @return array{label: string, value: mixed}|null */
    private function findCustomProperty(string $label): ?array
    {
        foreach ($this->customProperties as $property) {
            if ($property['label'] === $label) {
                return $property;
            }
        }

        return null;
    }

    private function memberDate(string $field): ?DateTimeImmutable
    {
        $value = $this->fields[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) && !str_contains($value, "\0")) {
            $format = str_contains($value, '.') ? 'd.m.Y' : 'Y-m-d';
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
            if ($date !== false && $date->format($format) === $value && $date->format('Y') !== '0000') {
                return $date;
            }
        }

        throw new UnexpectedValueException("Member field {$field} does not contain a valid date.");
    }

    private static function calendarDate(?DateTimeImmutable $date): DateTimeImmutable
    {
        $date ??= new DateTimeImmutable('today');

        // Compare local calendar dates at UTC midnight.
        return (new DateTimeImmutable('@0'))->setDate(
            (int) $date->format('Y'),
            (int) $date->format('m'),
            (int) $date->format('d'),
        );
    }

    private function text(string $key): ?string
    {
        $value = $this->fields[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @return list<string>|null */
    private function textList(string $key): ?array
    {
        $values = $this->fields[$key] ?? null;
        if (!is_array($values) || !array_is_list($values)) {
            return null;
        }

        foreach ($values as $value) {
            if (!is_string($value)) {
                return null;
            }
        }

        // The API sends [""] for a member without entries.
        return array_values(array_filter($values, static fn (string $value): bool => $value !== ''));
    }

    private static function asArrays(#[SensitiveParameter] mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map(self::asArrays(...), $value) : $value;
    }
}
