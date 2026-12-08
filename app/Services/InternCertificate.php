<?php

namespace App\Services;

use App\Models\Intern;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The internship certificate (Sertifikat Magang): the master blank of the intern's Klien carries the frame,
 * the logo and the title, and the wording is written on top from the intern's own data. Each Klien uploads
 * its own blank (Klien > Sertifikat Magang), so one client's logo never ends up on another's certificate.
 *
 * The page is drawn with GD and wrapped into a one-page PDF, so no PDF library is needed. A blank works
 * as long as it has these proportions and leaves the area under the title empty.
 */
class InternCertificate
{
    /** Width and height of the blank the text positions below are measured on. */
    public const BLANK_WIDTH = 1536;

    public const BLANK_HEIGHT = 1024;

    /** The page is drawn larger than the blank so the text stays sharp in print. */
    private const SCALE = 2;

    /** Horizontal centre of the text column and the widest a line may get, in blank pixels. */
    private const CENTER_X = 769;

    private const MAX_LINE_WIDTH = 740;

    /** @var array{0: int, 1: int, 2: int} */
    private const INK = [14, 29, 68];

    private const FONT_SCRIPT = 'GreatVibes-Regular.ttf';

    private const FONT_REGULAR = 'CrimsonText-Regular.ttf';

    private const FONT_BOLD = 'CrimsonText-Bold.ttf';

    /** PDF page width in points (A4 landscape); the height follows the blank's proportions. */
    private const PAGE_WIDTH = 841.89;

    /**
     * A certificate states a finished programme, so it is for the status Selesai with nothing missing.
     */
    public function canBeIssuedFor(Intern $intern): bool
    {
        return $intern->status === 'completed' && $this->missingFor($intern) === [];
    }

    /**
     * What still has to be filled in before the certificate can be made, in the panel's own words.
     *
     * @return list<string>
     */
    public function missingFor(Intern $intern): array
    {
        return array_keys(array_filter([
            'Posisi' => blank($intern->position),
            'tanggal Mulai' => $intern->start_date === null,
            'tanggal Selesai' => $intern->end_date === null,
            'blanko sertifikat di data Klien' => ! $this->hasBlankFor($intern),
        ]));
    }

    /**
     * Whether the intern's Klien has a blank that is still on the disk.
     */
    public function hasBlankFor(Intern $intern): bool
    {
        return $this->blankContents($intern) !== null;
    }

    public function fileName(Intern $intern): string
    {
        return 'Sertifikat_Magang_'.Str::of($this->recipientName($intern))->ascii()->replaceMatches('/[^A-Za-z0-9]+/', '_')->trim('_').'.pdf';
    }

    /**
     * The certificate as PDF bytes.
     */
    public function render(Intern $intern): string
    {
        if (! $this->canBeIssuedFor($intern)) {
            throw new RuntimeException('Sertifikat hanya untuk magang berstatus Selesai yang posisi, tanggal, dan blanko kliennya lengkap.');
        }

        $page = $this->blankPage($intern);

        foreach ($this->lines($intern) as $line) {
            $this->writeLine($page, $line['segments'], $line['size'], $line['baseline']);
        }

        ob_start();
        imagejpeg($page, null, 90);
        $jpeg = (string) ob_get_clean();

        return $this->wrapInPdf($jpeg, imagesx($page), imagesy($page), 'Certificate of Internship - '.$this->recipientName($intern));
    }

    /**
     * The wording, top to bottom. Sizes and baselines are in blank pixels.
     *
     * @return list<array{segments: list<array{text: string, font: string, tracking?: float}>, size: float, baseline: int}>
     */
    private function lines(Intern $intern): array
    {
        $period = $intern->start_date->format('j F Y').' – '.$intern->end_date->format('j F Y');

        return [
            ['segments' => [['text' => 'This certificate is proudly presented to', 'font' => self::FONT_REGULAR]], 'size' => 31, 'baseline' => 369],
            ['segments' => [['text' => $this->recipientName($intern), 'font' => self::FONT_SCRIPT]], 'size' => 96, 'baseline' => 480],
            ['segments' => [['text' => 'for successfully completing the Internship Program as', 'font' => self::FONT_REGULAR]], 'size' => 31, 'baseline' => 572],
            ['segments' => [['text' => $this->position($intern), 'font' => self::FONT_BOLD, 'tracking' => 3]], 'size' => 50, 'baseline' => 640],
            ['segments' => [
                ['text' => 'at  ', 'font' => self::FONT_REGULAR],
                ['text' => $this->organization($intern), 'font' => self::FONT_BOLD, 'tracking' => 2.5],
            ], 'size' => 37, 'baseline' => 694],
            ['segments' => [['text' => "during the period of {$period}.", 'font' => self::FONT_REGULAR]], 'size' => 29, 'baseline' => 756],
            ['segments' => [['text' => 'We appreciate the dedication, contribution, and valuable support', 'font' => self::FONT_REGULAR]], 'size' => 27, 'baseline' => 817],
            ['segments' => [['text' => 'shown throughout the internship program.', 'font' => self::FONT_REGULAR]], 'size' => 27, 'baseline' => 851],
        ];
    }

    /**
     * The name as written on the certificate. A name stored in one case (ALL CAPS is common in imports) is
     * put in title case: the script font is unreadable in capitals.
     */
    private function recipientName(Intern $intern): string
    {
        $name = Str::squish((string) $intern->full_name);

        if ($name === mb_strtoupper($name) || $name === mb_strtolower($name)) {
            return Str::title(mb_strtolower($name));
        }

        return $name;
    }

    /**
     * The position as HR entered it, e.g. "IT SUPPORT".
     */
    private function position(Intern $intern): string
    {
        return mb_strtoupper(Str::squish((string) $intern->position));
    }

    /**
     * The name the Klien issues certificates under: its "Nama di Sertifikat", else its own name; the badan
     * usaha itself when it has no Klien.
     */
    private function organization(Intern $intern): string
    {
        $tenant = $intern->company?->tenant;

        return mb_strtoupper(Str::squish((string) ($tenant?->intern_certificate_name ?: $tenant?->name ?: $intern->company?->name)));
    }

    /**
     * The uploaded blank of the intern's Klien; null when there is none or the file is gone.
     */
    private function blankContents(Intern $intern): ?string
    {
        $path = $intern->company?->tenant?->intern_certificate_blank;

        if (blank($path)) {
            return null;
        }

        return Storage::disk(config('filesystems.default'))->get($path);
    }

    private function blankPage(Intern $intern): GdImage
    {
        $blank = @imagecreatefromstring((string) $this->blankContents($intern));

        if ($blank === false) {
            throw new RuntimeException('Blanko sertifikat magang klien ini tidak bisa dibaca; unggah ulang PNG atau JPG di data Klien.');
        }

        $page = imagecreatetruecolor(self::BLANK_WIDTH * self::SCALE, self::BLANK_HEIGHT * self::SCALE);
        imagecopyresampled($page, $blank, 0, 0, 0, 0, imagesx($page), imagesy($page), imagesx($blank), imagesy($blank));

        return $page;
    }

    /**
     * Write one centred line; it shrinks until it fits the text column.
     *
     * @param  list<array{text: string, font: string, tracking?: float}>  $segments
     */
    private function writeLine(GdImage $page, array $segments, float $size, int $baseline): void
    {
        $width = $this->lineWidth($segments, $size);

        if ($width > self::MAX_LINE_WIDTH) {
            $size *= self::MAX_LINE_WIDTH / $width;
            $width = $this->lineWidth($segments, $size);
        }

        $ink = imagecolorallocate($page, ...self::INK);
        $points = $this->points($size);
        $x = (self::CENTER_X - $width / 2) * self::SCALE;
        $y = $baseline * self::SCALE;

        foreach ($segments as $segment) {
            $font = $this->fontPath($segment['font']);
            $tracking = ($segment['tracking'] ?? 0) * self::SCALE;

            // Tracked text goes letter by letter; the rest in one piece, which keeps the font's own kerning.
            $pieces = $tracking > 0 ? mb_str_split($segment['text']) : [$segment['text']];

            foreach ($pieces as $piece) {
                imagettftext($page, $points, 0, (int) round($x), $y, $ink, $font, $piece);
                $x += $this->advance($piece, $font, $points) + $tracking;
            }
        }
    }

    /**
     * Width of a line in blank pixels.
     *
     * @param  list<array{text: string, font: string, tracking?: float}>  $segments
     */
    private function lineWidth(array $segments, float $size): float
    {
        $points = $this->points($size);
        $width = 0.0;

        foreach ($segments as $index => $segment) {
            $font = $this->fontPath($segment['font']);
            $tracking = ($segment['tracking'] ?? 0) * self::SCALE;
            $pieces = $tracking > 0 ? mb_str_split($segment['text']) : [$segment['text']];

            foreach ($pieces as $piece) {
                $width += $this->advance($piece, $font, $points) + $tracking;
            }

            // No tracking after the last letter of the line: it would push the line off centre.
            if ($index === array_key_last($segments)) {
                $width -= $tracking;
            }
        }

        return $width / self::SCALE;
    }

    /**
     * How far the pen moves for a text, in page pixels. GD only reports the inked box, which drops spaces
     * at the ends, so the text is measured between two bars.
     */
    private function advance(string $text, string $font, float $points): float
    {
        $boxWidth = static function (string $measured) use ($font, $points): float {
            $box = imagettfbbox($points, 0, $font, $measured);

            return (float) ($box[2] - $box[0]);
        };

        return $boxWidth("|{$text}|") - $boxWidth('||');
    }

    /**
     * GD takes font sizes in points at 96 dpi; sizes here are in blank pixels.
     */
    private function points(float $size): float
    {
        return $size * self::SCALE * 0.75;
    }

    private function fontPath(string $font): string
    {
        return resource_path('fonts/certificate/'.$font);
    }

    /**
     * A one-page PDF that shows the JPEG edge to edge.
     */
    private function wrapInPdf(string $jpeg, int $width, int $height, string $title): string
    {
        $pageWidth = number_format(self::PAGE_WIDTH, 2, '.', '');
        $pageHeight = number_format(self::PAGE_WIDTH * $height / $width, 2, '.', '');
        $content = "q {$pageWidth} 0 0 {$pageHeight} 0 0 cm /Im0 Do Q";
        $title = '<FEFF'.strtoupper(bin2hex(mb_convert_encoding($title, 'UTF-16BE', 'UTF-8'))).'>';

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$pageWidth} {$pageHeight}] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>",
            "<< /Type /XObject /Subtype /Image /Width {$width} /Height {$height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($jpeg)." >>\nstream\n{$jpeg}\nendstream",
            '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream",
            "<< /Title {$title} /Producer (Ontime) >>",
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R /Info 6 0 R >>'."\nstartxref\n{$xrefOffset}\n%%EOF\n";
    }
}
