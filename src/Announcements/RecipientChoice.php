<?php

declare(strict_types=1);

namespace ReBuji\Announcements;

use ReBuji\Employees\Cities;
use ReBuji\Employees\CityChoice;
use ReBuji\Employees\Employee;

/**
 * Who an announcement goes to, as picked on the form: everyone, departments, prefectures, municipalities and
 * individuals, combined as a union (manual-contact design 5.1).
 *
 * @author shimomo
 */
final readonly class RecipientChoice
{
    /**
     * @param list<string> $departments
     * @param list<string> $prefectures prefecture codes
     * @param list<string> $cities municipality codes
     * @param list<int> $employeeIds
     */
    public function __construct(
        public bool $everyone,
        public array $departments,
        public array $prefectures,
        public array $cities,
        public array $employeeIds,
    ) {
        //
    }

    /**
     * @param array<array-key, mixed> $input the posted form
     */
    public static function fromInput(array $input): self
    {
        return new self(
            ($input['everyone'] ?? null) === '1',
            self::strings($input['departments'] ?? null),
            self::strings($input['prefectures'] ?? null),
            self::strings($input['cities'] ?? null),
            array_map(intval(...), array_values(array_filter(self::strings($input['employees'] ?? null), ctype_digit(...)))),
        );
    }

    public function isEmpty(): bool
    {
        return !$this->everyone && $this->departments === [] && $this->prefectures === [] && $this->cities === [] && $this->employeeIds === [];
    }

    /**
     * @param list<Employee> $active
     *
     * @return list<Employee> those who match any choice, in the order of $active
     */
    public function pick(array $active): array
    {
        return array_values(array_filter($active, fn(Employee $employee): bool => $this->everyone || $this->matches($employee)));
    }

    /**
     * @param list<Employee> $employees
     *
     * @return list<string>
     */
    public static function departmentsOf(array $employees): array
    {
        $departments = array_unique(array_filter(
            array_map(static fn(Employee $employee): string => $employee->department, $employees),
            static fn(string $department): bool => $department !== '',
        ));
        sort($departments);

        return $departments;
    }

    /**
     * @param list<Employee> $employees
     *
     * @return list<array{code: string, name: string, cities: list<array{code: string, name: string}>}>
     */
    public static function regionsOf(array $employees): array
    {
        $found = [];

        foreach ($employees as $employee) {
            foreach ($employee->cities as $registered) {
                $city = Cities::find($registered->code);

                if ($city !== null) {
                    $found[] = $city;
                }
            }
        }

        // Codes are digits, so they are compared as strings here instead of being used as array keys (PHP turns those into ints)
        usort($found, static fn(CityChoice $a, CityChoice $b): int => strcmp($a->prefectureCode, $b->prefectureCode) ?: strcmp($a->code, $b->code));
        $list = [];

        foreach ($found as $city) {
            $last = count($list) - 1;

            if ($last < 0 || $list[$last]['code'] !== $city->prefectureCode) {
                $list[] = ['code' => $city->prefectureCode, 'name' => $city->prefectureName, 'cities' => []];
                $last++;
            }

            $cities = $list[$last]['cities'];

            if ($cities === [] || $cities[count($cities) - 1]['code'] !== $city->code) {
                $list[$last]['cities'][] = ['code' => $city->code, 'name' => $city->label()];
            }
        }

        // Entries are only ever added at the end; Psalm loses that once one is changed in place.
        return array_values($list);
    }

    private function matches(Employee $employee): bool
    {
        if (in_array($employee->id, $this->employeeIds, true) || in_array($employee->department, $this->departments, true)) {
            return true;
        }

        foreach ($employee->cities as $registered) {
            if (in_array($registered->code, $this->cities, true)) {
                return true;
            }

            $city = Cities::find($registered->code);

            if ($city !== null && in_array($city->prefectureCode, $this->prefectures, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The values checked in a group of the form. An empty one, which the form never sends, would pick everyone without a
     * department.
     *
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, static fn(mixed $item): bool => is_string($item) && $item !== '')) : [];
    }
}
