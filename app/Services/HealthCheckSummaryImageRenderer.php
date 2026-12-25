<?php

declare(strict_types=1);

namespace App\Services;

use Imagick;
use ImagickDraw;
use ImagickPixel;

final class HealthCheckSummaryImageRenderer
{
    private const WIDTH = 800;
    private const MARGIN = 28;
    private const ROW_HEIGHT = 42;
    private const HEADER_HEIGHT = 108;
    private const FONT = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
    private const FONT_BOLD = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
    private const MAX_ROWS = 30;

    /** @return list<string> PNG pages, with no silent truncation */
    public function render(array $sections, bool $current): array
    {
        return array_map(fn (array $rows): string => $this->renderPage($rows, $current), $this->pages($sections));
    }

    private function pages(array $sections): array
    {
        $pages = [];
        $page = [];
        foreach ($sections as $section) {
            $header = [
                'name' => 'Подписка '.$section['name'], 'healthy' => $section['healthy'],
                'total' => $section['total'], 'heading' => true,
                'status' => $section['total'] > 0 && $section['healthy'] === $section['total'] ? 'healthy' : 'warning',
            ];
            if (count($page) >= self::MAX_ROWS - 1) {
                $pages[] = $page;
                $page = [];
            }
            $page[] = $header;
            foreach ($section['rows'] as $row) {
                if (count($page) >= self::MAX_ROWS) {
                    $pages[] = $page;
                    $page = [$header];
                }
                $page[] = $row;
            }
        }
        if ($page !== [] || $pages === []) {
            $pages[] = $page === [] ? [['name' => 'Нет активных подписок для проверки', 'status' => 'warning', 'total' => null, 'healthy' => null]] : $page;
        }

        return $pages;
    }

    private function renderPage(array $rows, bool $current): string
    {
        $height = self::HEADER_HEIGHT + count($rows) * self::ROW_HEIGHT + 48;
        $image = new Imagick();
        $image->newImage(self::WIDTH, $height, new ImagickPixel('#f8fafc'));
        $image->setImageFormat('png');
        $draw = new ImagickDraw();
        $draw->setTextAntialias(true);
        $draw->setStrokeAntialias(true);

        try {
            $this->text($image, $draw, self::MARGIN, 44, 'Состояние подписок', '#0f172a', 30, true);
            $this->text($image, $draw, self::MARGIN, 76, $current ? 'Текущие результаты' : 'Проверки за последние 30 минут', '#64748b', 17);
            foreach ($rows as $index => $row) {
                $this->drawRow($image, $draw, $row, self::HEADER_HEIGHT + $index * self::ROW_HEIGHT);
            }
            $this->text($image, $draw, self::MARGIN, $height - 20, '✓ Все прошли     ! Частично / нет данных     × Ошибка', '#64748b', 15);

            return $image->getImageBlob();
        } finally {
            $draw->clear();
            $image->clear();
            $image->destroy();
        }
    }

    private function drawRow(Imagick $image, ImagickDraw $draw, array $row, int $top): void
    {
        $heading = $row['heading'] ?? false;
        [$glyph, $color] = match ($row['status']) {
            'healthy' => ['✓', '#15803d'],
            'unhealthy' => ['×', '#b91c1c'],
            default => ['!', '#b45309'],
        };
        $this->rectangle($image, self::MARGIN, $top, self::WIDTH - self::MARGIN, $top + self::ROW_HEIGHT,
            $heading ? '#e2e8f0' : '#ffffff');

        $name = preg_replace('/[\x{1F1E6}-\x{1F1FF}]{2}\s*/u', '', (string) $row['name']) ?? $row['name'];
        $name = $this->fitName($image, $draw, $name, $heading);
        $this->text($image, $draw, $heading ? self::MARGIN + 12 : self::MARGIN + 38, $top + 28, $name, '#0f172a', $heading ? 19 : 17, $heading);
        if (! $heading) {
            $this->text($image, $draw, self::MARGIN + 14, $top + 28, $glyph, $color, 21, true);
        }
        if ($row['total'] !== null) {
            $draw->setTextAlignment(Imagick::ALIGN_RIGHT);
            $this->text($image, $draw, self::WIDTH - self::MARGIN - 14, $top + 28,
                $row['healthy'].'/'.$row['total'], $color, 20, true);
            $draw->setTextAlignment(Imagick::ALIGN_LEFT);
        }
    }

    private function fitName(Imagick $image, ImagickDraw $draw, string $name, bool $heading): string
    {
        $draw->setFont($heading ? self::FONT_BOLD : self::FONT);
        $draw->setFontSize($heading ? 19 : 17);
        $draw->setTextAlignment(Imagick::ALIGN_LEFT);
        $limit = self::WIDTH - 2 * self::MARGIN - 150;
        $short = mb_strimwidth($name, 0, 68, '…');
        while (mb_strlen($short) > 1 && $image->queryFontMetrics($draw, $short)['textWidth'] > $limit) {
            $short = mb_substr($short, 0, -2).'…';
        }

        return $short;
    }

    private function text(Imagick $image, ImagickDraw $draw, int $x, int $y, string $text, string $color, int $size, bool $bold = false): void
    {
        $draw->setFont($bold ? self::FONT_BOLD : self::FONT);
        $draw->setFontSize($size);
        $draw->setFillColor(new ImagickPixel($color));
        $image->annotateImage($draw, $x, $y, 0, mb_scrub($text, 'UTF-8'));
    }

    private function rectangle(Imagick $image, int $left, int $top, int $right, int $bottom, string $fill): void
    {
        $shape = new ImagickDraw();
        $shape->setFillColor(new ImagickPixel($fill));
        $shape->setStrokeColor(new ImagickPixel('#cbd5e1'));
        $shape->setStrokeWidth(1);
        $shape->rectangle($left, $top, $right, $bottom);
        $image->drawImage($shape);
        $shape->clear();
    }
}
