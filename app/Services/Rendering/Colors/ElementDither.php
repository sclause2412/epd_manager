<?php

declare(strict_types=1);

namespace App\Services\Rendering\Colors;

use InvalidArgumentException;

final class ElementDither
{
    public const METHODS = ['none', 'blue-noise', 'floyd-steinberg', 'ordered', 'atkinson', 'jarvis', 'stucki'];

    private const SIZE = 32;

    /** @var list<int>|null */
    private static ?array $blueNoise = null;

    /** @var array<int, array{float, float, float}> */
    private array $errors = [];

    public function __construct(
        private readonly int $width,
        private readonly int $height,
        private readonly string $owners,
    ) {}

    public static function ownerAt(string $owners, int $position): int
    {
        $offset = $position * 4;

        return ord($owners[$offset])
            | (ord($owners[$offset + 1]) << 8)
            | (ord($owners[$offset + 2]) << 16)
            | (ord($owners[$offset + 3]) << 24);
    }

    public function color(int $rgb, int $x, int $y, int $owner, DisplayPalette $palette, string $method): int
    {
        return $palette->rgb($this->index($rgb, $x, $y, $owner, $palette, $method));
    }

    public function index(int $rgb, int $x, int $y, int $owner, DisplayPalette $palette, string $method): int
    {
        throw_unless(in_array($method, self::METHODS, true), InvalidArgumentException::class, 'Invalid dithering method.');
        if ($method === 'none') {
            return $palette->nearest($rgb);
        }
        if ($method === 'ordered') {
            return $palette->ordered($rgb, $x, $y);
        }
        if ($method === 'blue-noise') {
            self::$blueNoise ??= self::blueNoise();
            $rank = self::$blueNoise[($y % self::SIZE) * self::SIZE + ($x % self::SIZE)];

            return $palette->threshold($rgb, ($rank + 0.5) / (self::SIZE * self::SIZE));
        }

        $position = $y * $this->width + $x;
        $error = $this->errors[$position] ?? [0.0, 0.0, 0.0];
        unset($this->errors[$position]);
        $linear = [
            max(0.0, min(1.0, self::linear(($rgb >> 16) & 255) + $error[0])),
            max(0.0, min(1.0, self::linear(($rgb >> 8) & 255) + $error[1])),
            max(0.0, min(1.0, self::linear($rgb & 255) + $error[2])),
        ];
        $adjusted = (self::srgb($linear[0]) << 16) | (self::srgb($linear[1]) << 8) | self::srgb($linear[2]);
        $index = $palette->nearest($adjusted);
        $selected = $palette->rgb($index);
        $difference = [
            $linear[0] - self::linear(($selected >> 16) & 255),
            $linear[1] - self::linear(($selected >> 8) & 255),
            $linear[2] - self::linear($selected & 255),
        ];
        foreach (self::kernel($method) as [$dx, $dy, $weight]) {
            $targetX = $x + $dx;
            $targetY = $y + $dy;
            if ($targetX < 0 || $targetX >= $this->width || $targetY >= $this->height) {
                continue;
            }
            $target = $targetY * $this->width + $targetX;
            if (self::ownerAt($this->owners, $target) !== $owner) {
                continue;
            }
            $prior = $this->errors[$target] ?? [0.0, 0.0, 0.0];
            $this->errors[$target] = [
                $prior[0] + $difference[0] * $weight,
                $prior[1] + $difference[1] * $weight,
                $prior[2] + $difference[2] * $weight,
            ];
        }

        return $index;
    }

    private static function linear(int $channel): float
    {
        $value = $channel / 255;

        return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }

    private static function srgb(float $value): int
    {
        $value = $value <= 0.0031308 ? 12.92 * $value : 1.055 * ($value ** (1 / 2.4)) - 0.055;

        return (int) round(max(0.0, min(1.0, $value)) * 255);
    }

    /** @return list<array{int, int, float}> */
    private static function kernel(string $method): array
    {
        return match ($method) {
            'floyd-steinberg' => [[1, 0, 7 / 16], [-1, 1, 3 / 16], [0, 1, 5 / 16], [1, 1, 1 / 16]],
            'atkinson' => [[1, 0, 1 / 8], [2, 0, 1 / 8], [-1, 1, 1 / 8], [0, 1, 1 / 8], [1, 1, 1 / 8], [0, 2, 1 / 8]],
            'jarvis' => [
                [1, 0, 7 / 48], [2, 0, 5 / 48], [-2, 1, 3 / 48], [-1, 1, 5 / 48], [0, 1, 7 / 48], [1, 1, 5 / 48], [2, 1, 3 / 48],
                [-2, 2, 1 / 48], [-1, 2, 3 / 48], [0, 2, 5 / 48], [1, 2, 3 / 48], [2, 2, 1 / 48],
            ],
            'stucki' => [
                [1, 0, 8 / 42], [2, 0, 4 / 42], [-2, 1, 2 / 42], [-1, 1, 4 / 42], [0, 1, 8 / 42], [1, 1, 4 / 42], [2, 1, 2 / 42],
                [-2, 2, 1 / 42], [-1, 2, 2 / 42], [0, 2, 4 / 42], [1, 2, 2 / 42], [2, 2, 1 / 42],
            ],
            default => throw new InvalidArgumentException('Invalid error-diffusion method.'),
        };
    }

    /** @return list<int> */
    private static function blueNoise(): array
    {
        $count = self::SIZE * self::SIZE;
        $order = range(0, $count - 1);
        usort($order, static fn (int $a, int $b): int => strcmp(hash('sha256', (string) $a), hash('sha256', (string) $b)));
        $occupied = array_fill(0, $count, false);
        foreach (array_slice($order, 0, intdiv($count, 2)) as $index) {
            $occupied[$index] = true;
        }
        $weights = [];
        for ($dy = -3; $dy <= 3; $dy++) {
            for ($dx = -3; $dx <= 3; $dx++) {
                $weights[] = [$dx, $dy, exp(-($dx * $dx + $dy * $dy) / 4.5)];
            }
        }
        $energy = array_fill(0, $count, 0.0);
        foreach ($occupied as $index => $present) {
            if ($present) {
                self::updateEnergy($energy, $index, 1, $weights);
            }
        }
        for ($iteration = 0; $iteration < $count; $iteration++) {
            $cluster = self::extreme($occupied, $energy, true);
            $occupied[$cluster] = false;
            self::updateEnergy($energy, $cluster, -1, $weights);
            $void = self::extreme($occupied, $energy, false);
            $occupied[$void] = true;
            self::updateEnergy($energy, $void, 1, $weights);
            if ($cluster === $void) {
                break;
            }
        }
        $ranks = array_fill(0, $count, 0);
        $lowOccupied = $occupied;
        $lowEnergy = $energy;
        for ($rank = intdiv($count, 2) - 1; $rank >= 0; $rank--) {
            $index = self::extreme($lowOccupied, $lowEnergy, true);
            $ranks[$index] = $rank;
            $lowOccupied[$index] = false;
            self::updateEnergy($lowEnergy, $index, -1, $weights);
        }
        for ($rank = intdiv($count, 2); $rank < $count; $rank++) {
            $index = self::extreme($occupied, $energy, false);
            $ranks[$index] = $rank;
            $occupied[$index] = true;
            self::updateEnergy($energy, $index, 1, $weights);
        }

        return array_values($ranks);
    }

    /**
     * @param  array<int, bool>  $occupied
     * @param  array<int, float>  $energy
     */
    private static function extreme(array $occupied, array $energy, bool $cluster): int
    {
        $best = -1;
        $value = $cluster ? -INF : INF;
        foreach ($occupied as $index => $present) {
            if ($present === $cluster && ($cluster ? $energy[$index] > $value : $energy[$index] < $value)) {
                $best = $index;
                $value = $energy[$index];
            }
        }
        throw_if($best < 0, InvalidArgumentException::class, 'Cannot construct blue-noise threshold matrix.');

        return $best;
    }

    /**
     * @param  array<int, float>  $energy
     * @param  list<array{int, int, float}>  $weights
     */
    private static function updateEnergy(array &$energy, int $index, int $direction, array $weights): void
    {
        $x = $index % self::SIZE;
        $y = intdiv($index, self::SIZE);
        foreach ($weights as [$dx, $dy, $weight]) {
            $target = (($y + $dy + self::SIZE) % self::SIZE) * self::SIZE + (($x + $dx + self::SIZE) % self::SIZE);
            $energy[$target] += $direction * $weight;
        }
    }
}
