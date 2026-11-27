<?php

declare(strict_types=1);

namespace Scumi\Vereinsflieger\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Scumi\Vereinsflieger\ApiException;
use Scumi\Vereinsflieger\Failure;
use Scumi\Vereinsflieger\Members\Member;
use UnexpectedValueException;

final class MemberTest extends TestCase
{
    public function testExposesCommonFieldsAndKeepsTheCompleteRow(): void
    {
        $member = Member::fromResponse(json_decode(<<<'JSON'
            {
                "uid": "123",
                "memberid": "0042",
                "firstname": "Alex",
                "lastname": "Example",
                "memberstatus": "aktiv",
                "prop7": {"name": "Shared label", "value": 0},
                "prop8": {"name": "Shared label", "value": ""},
                "prop9": {"name": "Optional", "value": null},
                "postofficebox": "",
                "msid": "5",
                "flightdiscount2": "0",
                "roles": [""],
                "stateassociation": [],
                "accounts": [{"name": "Example account"}],
                "new_field": {"details": [{"key": "value"}]}
            }
            JSON, flags: JSON_THROW_ON_ERROR));

        self::assertSame(123, $member->uid());
        self::assertSame('0042', $member->memberNumber());
        self::assertSame('Alex', $member->firstName());
        self::assertSame('Example', $member->lastName());
        self::assertSame('aktiv', $member->status());
        self::assertSame([
            7 => ['label' => 'Shared label', 'value' => 0],
            8 => ['label' => 'Shared label', 'value' => ''],
            9 => ['label' => 'Optional', 'value' => null],
        ], $member->customProperties());
        self::assertSame(0, $member->customProperty('Shared label'));
        self::assertNull($member->customProperty('shared label'));
        self::assertNull($member->customProperty('Optional'));
        self::assertTrue($member->hasCustomProperty('Shared label'));
        self::assertTrue($member->hasCustomProperty('Optional'));
        self::assertFalse($member->hasCustomProperty('shared label'));
        self::assertFalse($member->hasCustomProperty('Missing'));

        $fields = $member->fields();
        self::assertSame('123', $fields['uid']);
        self::assertSame(['name' => 'Shared label', 'value' => ''], $fields['prop8']);
        self::assertSame('', $fields['postofficebox']);
        self::assertSame('5', $fields['msid']);
        self::assertSame('0', $fields['flightdiscount2']);
        self::assertSame([''], $fields['roles']);
        self::assertSame([], $fields['stateassociation']);
        self::assertSame([['name' => 'Example account']], $fields['accounts']);
        $fields['new_field']['details'][0]['key'] = 'changed';
        self::assertSame(['details' => [['key' => 'value']]], $member->fields()['new_field']);
    }

    public function testNormalizesIntegerMemberNumbersAndAllowsMissingDetails(): void
    {
        $member = Member::fromResponse((object) ['uid' => 123, 'memberid' => 42]);

        self::assertSame('42', $member->memberNumber());
        self::assertSame(42, $member->fields()['memberid']);
        self::assertNull($member->firstName());
        self::assertNull($member->lastName());
        self::assertNull($member->status());
        self::assertSame([], $member->customProperties());
        self::assertNull(Member::fromResponse((object) ['uid' => 124])->memberNumber());
    }

    public function testExposesStandardContactAndMembershipFields(): void
    {
        $member = Member::fromResponse((object) [
            'uid' => '123',
            'title' => 'Dr.',
            'nickname' => 'Alex',
            'email' => 'alex@example.test',
            'homenumber' => '',
            'mobilenumber' => '012345',
            'phonenumber' => '067890',
            'street' => 'Example Street 1',
            'zipcode' => '01234',
            'town' => 'Example Town',
            'country' => 'DE',
            'birthday' => '01.01.1990',
            'memberbegin' => '01.01.2020',
            'memberend' => '',
            'roles' => [''],
            'sector' => ['', 'Segelflug'],
            'functions' => [],
            'educations' => ['Flight training'],
        ]);

        self::assertSame('Dr.', $member->title());
        self::assertSame('Alex', $member->nickname());
        self::assertSame('alex@example.test', $member->email());
        self::assertSame('', $member->homePhone());
        self::assertSame('012345', $member->mobilePhone());
        self::assertSame('067890', $member->workPhone());
        self::assertSame('Example Street 1', $member->street());
        self::assertSame('01234', $member->postalCode());
        self::assertSame('Example Town', $member->town());
        self::assertSame('DE', $member->country());
        self::assertSame('01.01.1990', $member->birthDate());
        self::assertSame('01.01.2020', $member->memberBegin());
        self::assertSame('', $member->memberEnd());
        self::assertSame([], $member->roles());
        self::assertSame(['Segelflug'], $member->sectors());
        self::assertSame([], $member->functions());
        self::assertSame(['Flight training'], $member->educations());
    }

    public function testKeepsUnexpectedOptionalValuesAvailableInFields(): void
    {
        $member = Member::fromResponse((object) [
            'uid' => 123,
            'email' => ['unexpected'],
            'roles' => [42],
            'firstname' => null,
            'lastname' => [],
        ]);

        self::assertNull($member->email());
        self::assertNull($member->roles());
        self::assertNull($member->firstName());
        self::assertNull($member->lastName());
        self::assertSame([], $member->fields()['lastname']);
        self::assertNull($member->memberEnd());
        self::assertNull($member->sectors());
        self::assertSame(['unexpected'], $member->fields()['email']);
        self::assertSame([42], $member->fields()['roles']);
    }

    public function testBuildsAFullNameFromTheAvailableNames(): void
    {
        $member = Member::fromResponse((object) [
            'uid' => 17, 'firstname' => ' Alex ', 'lastname' => ' van Dijk ', 'title' => 'Dr.',
        ]);

        self::assertSame('Alex van Dijk', $member->fullName());
        self::assertSame('van Dijk, Alex', $member->fullName(reverse: true));
        self::assertSame('Example', Member::fromResponse((object) ['uid' => 17, 'lastname' => 'Example'])->fullName(reverse: true));
        self::assertSame('Alex', Member::fromResponse((object) ['uid' => 17, 'firstname' => 'Alex'])->fullName(reverse: true));
        self::assertNull(Member::fromResponse((object) ['uid' => 17, 'firstname' => ' '])->fullName(reverse: true));
    }

    #[DataProvider('ages')]
    public function testCalculatesAgeOnTheGivenCalendarDate(?string $birthday, string $date, ?int $expected): void
    {
        $member = Member::fromResponse((object) ['uid' => 17, 'birthday' => $birthday]);

        self::assertSame($expected, $member->ageOn(new DateTimeImmutable($date)));
    }

    public static function ages(): iterable
    {
        yield 'day before birthday' => ['15.03.2000', '2026-03-14', 25];
        yield 'birthday in requested time zone' => ['2000-03-15', '2026-03-15T00:01:00+14:00', 26];
        yield 'birth day' => ['2026-03-15', '2026-03-15', 0];
        yield 'date before birth' => ['2026-03-15', '2026-03-14', null];
        yield 'before leap-day anniversary' => ['2000-02-29', '2025-02-28', 24];
        yield 'after leap-day anniversary' => ['2000-02-29', '2025-03-01', 25];
        yield 'missing birthday' => [null, '2026-03-15', null];
        yield 'empty birthday' => ['', '2026-03-15', null];
    }

    public function testAgeDefaultsToToday(): void
    {
        $birthday = new DateTimeImmutable('today -25 years -14 days');
        $member = Member::fromResponse((object) ['uid' => 17, 'birthday' => $birthday->format('d.m.Y')]);

        self::assertSame(25, $member->ageOn());
        self::assertSame(25, $member->ageOn(null));
    }

    #[DataProvider('invalidBirthDates')]
    public function testAgeRejectsAnUnusableBirthday(mixed $birthday): void
    {
        $member = Member::fromResponse((object) ['uid' => 17, 'birthday' => $birthday]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('birthday');
        $member->ageOn();
    }

    public static function invalidBirthDates(): iterable
    {
        yield 'invalid birthday' => ['31.02.2000'];
        yield 'relative birthday' => ['yesterday'];
        yield 'incomplete birthday' => ['2000-03'];
        yield 'unexpected type' => [[]];
    }

    #[DataProvider('membershipYears')]
    public function testCountsCompletedYearsOfMembership(?string $begin, mixed $end, string $date, ?int $expected): void
    {
        $member = Member::fromResponse((object) ['uid' => 17, 'memberbegin' => $begin, 'memberend' => $end]);

        self::assertSame($expected, $member->yearsOfMembershipOn(new DateTimeImmutable($date)));
    }

    public static function membershipYears(): iterable
    {
        yield 'before first anniversary' => ['15.03.2025', null, '2026-03-14', 0];
        yield 'first anniversary' => ['2025-03-15', '', '2026-03-15T00:01:00+14:00', 1];
        yield 'before start' => ['2025-03-15', null, '2025-03-14', null];
        yield 'future end date' => ['2025-03-15', '2028-03-15', '2026-03-15', 1];
        yield 'ends on anniversary' => ['2025-03-15', '2026-03-15', '2030-06-01', 1];
        yield 'ends before anniversary' => ['2025-03-15', '14.03.2026', '2030-06-01', 0];
        yield 'before leap-day anniversary' => ['2024-02-29', null, '2025-02-28', 0];
        yield 'after leap-day anniversary' => ['2024-02-29', null, '2025-03-01', 1];
        yield 'missing start' => [null, null, '2026-03-15', null];
    }

    public function testMembershipYearsDefaultToToday(): void
    {
        $begin = new DateTimeImmutable('today -4 years -14 days');
        $member = Member::fromResponse((object) ['uid' => 17, 'memberbegin' => $begin->format('Y-m-d')]);

        self::assertSame(4, $member->yearsOfMembershipOn());
    }

    #[DataProvider('invalidMembershipDates')]
    public function testMembershipYearsRejectUnusableDates(mixed $begin, mixed $end): void
    {
        $member = Member::fromResponse((object) ['uid' => 17, 'memberbegin' => $begin, 'memberend' => $end]);

        $this->expectException(UnexpectedValueException::class);
        $member->yearsOfMembershipOn();
    }

    public static function invalidMembershipDates(): iterable
    {
        yield 'invalid start' => ['31.02.2024', null];
        yield 'invalid end' => ['2025-03-15', '31.02.2026'];
        yield 'non-string end' => ['2025-03-15', []];
        yield 'end before start' => ['2025-03-15', '2025-03-14'];
    }

    public function testChecksAssignedRolesByExactName(): void
    {
        $member = Member::fromResponse((object) ['uid' => 17, 'roles' => ['', 'Fluglehrer']]);

        self::assertTrue($member->hasRole('Fluglehrer'));
        self::assertFalse($member->hasRole('fluglehrer'));
        self::assertFalse($member->hasRole(''));
        self::assertFalse(Member::fromResponse((object) ['uid' => 17])->hasRole('Fluglehrer'));
    }

    public function testChecksAssignedSectorsByExactName(): void
    {
        $member = Member::fromResponse((object) ['uid' => 17, 'sector' => ['', 'Segelflug']]);

        self::assertTrue($member->belongsToSector('Segelflug'));
        self::assertFalse($member->belongsToSector('segelflug'));
        self::assertFalse($member->belongsToSector(''));
        self::assertFalse(Member::fromResponse((object) ['uid' => 17])->belongsToSector('Segelflug'));
    }

    public function testChecksUnfinishedTrainingByExactName(): void
    {
        $member = Member::fromResponse((object) ['uid' => 17, 'educations' => ['', 'Kunstflug']]);

        self::assertTrue($member->hasEducation('Kunstflug'));
        self::assertFalse($member->hasEducation('kunstflug'));
        self::assertFalse($member->hasEducation(''));
        self::assertFalse(Member::fromResponse((object) ['uid' => 17])->hasEducation('Kunstflug'));
    }

    public function testChecksAssignedFunctionsByExactName(): void
    {
        $member = Member::fromResponse((object) ['uid' => 17, 'functions' => ['', 'Kassenwart']]);

        self::assertTrue($member->hasFunction('Kassenwart'));
        self::assertFalse($member->hasFunction('kassenwart'));
        self::assertFalse($member->hasFunction(''));
        self::assertFalse(Member::fromResponse((object) ['uid' => 17])->hasFunction('Kassenwart'));
    }

    #[DataProvider('invalidRows')]
    public function testRejectsMalformedRows(array $row): void
    {
        try {
            Member::fromResponse((object) $row);
            self::fail('Expected a malformed-response exception');
        } catch (ApiException $exception) {
            self::assertSame(Failure::MalformedResponse, $exception->failure);
            self::assertSame('member-list', $exception->operation);
        }
    }

    public static function invalidRows(): iterable
    {
        yield [['firstname' => 'Missing UID']];
        yield [['uid' => '12.3']];
        yield [['uid' => '999999999999999999999999']];
        yield [['uid' => 123, 'memberid' => false]];
        yield [['uid' => 123, 'memberstatus' => []]];
        yield [['uid' => 123, 'prop7' => ['name' => 'Missing value']]];
        yield [['uid' => 123, 'prop7' => ['label' => 'Missing name', 'value' => '']]];
        yield [['uid' => 123, 'prop7' => 'Invalid property']];
    }
}
