<?php
// This file is part of Moodle - http://moodle.org/
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program.  If not, see <http://www.gnu.org/licenses/>.

namespace booktool_wordimport;

use context_module;
use stdClass;
use ZipArchive;

/**
 * Import a Word file into a book, and export a book to Word.
 *
 * @package    booktool_wordimport
 * @copyright  2026 Flintglade
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \booktool_wordimport\wordconverter
 */
final class wordimport_test extends \advanced_testcase {
    /** @var string A PNG image, 1 pixel square. */
    const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /**
     * Load the plugin's functions.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/book/tool/wordimport/locallib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * Create an empty book.
     *
     * @return array The book and its context
     */
    private function create_book(): array {
        $course = $this->getDataGenerator()->create_course();
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id, 'name' => 'Rivers']);
        return [$book, context_module::instance($book->cmid)];
    }

    /**
     * Write a small .docx file with two Heading 1 sections, a Heading 2, and an image.
     *
     * @return string Path to the file
     */
    private function create_docx(): string {
        $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $a = 'http://schemas.openxmlformats.org/drawingml/2006';
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";

        $paragraph = function (string $text, string $style = ''): string {
            $style = $style ? '<w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr>' : '';
            return "<w:p>{$style}<w:r><w:t>{$text}</w:t></w:r></w:p>";
        };
        $image = '<w:p><w:r><w:drawing><wp:inline><wp:extent cx="95250" cy="95250"/>' .
            '<wp:docPr id="1" name="Picture 1" descr="A dot"/>' .
            '<a:graphic><a:graphicData uri="' . $a . '/picture"><pic:pic>' .
            '<pic:nvPicPr><pic:cNvPr id="1" name="dot.png"/><pic:cNvPicPr/></pic:nvPicPr>' .
            '<pic:blipFill><a:blip r:embed="rId2"/></pic:blipFill></pic:pic></a:graphicData></a:graphic>' .
            '</wp:inline></w:drawing></w:r></w:p>';

        $filename = make_request_directory() . '/rivers.docx';
        $zip = new ZipArchive();
        $zip->open($filename, ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', $xml . "<w:document {$w} xmlns:r=\"{$rel}\" xmlns:a=\"{$a}/main\" " .
            "xmlns:pic=\"{$a}/picture\" xmlns:wp=\"{$a}/wordprocessingDrawing\"><w:body>" .
            $paragraph('The Danube', 'Heading1') . $paragraph('It passes four capitals.') . $image .
            $paragraph('Tributaries', 'Heading2') . $paragraph('The Sava is one.') .
            $paragraph('The Rhine', 'Heading1') . $paragraph('It ends in the North Sea.') .
            '</w:body></w:document>');
        $styles = '';
        foreach (['Heading1' => 'heading 1', 'Heading2' => 'heading 2'] as $id => $name) {
            $styles .= "<w:style w:type=\"paragraph\" w:styleId=\"{$id}\"><w:name w:val=\"{$name}\"/></w:style>";
        }
        $zip->addFromString('word/styles.xml', $xml . "<w:styles {$w}>{$styles}</w:styles>");
        $zip->addFromString('word/_rels/document.xml.rels', $xml .
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
            "<Relationship Id=\"rId2\" Type=\"{$rel}/image\" Target=\"media/dot.png\"/></Relationships>");
        $zip->addFromString('docProps/core.xml', $xml . '<cp:coreProperties ' .
            'xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" ' .
            'xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Rivers</dc:title></cp:coreProperties>');
        $zip->addFromString('word/media/dot.png', base64_decode(self::PNG));
        $zip->close();
        return $filename;
    }

    /**
     * Import the Word file and return the chapters it made.
     *
     * @param stdClass $book
     * @param context_module $context
     * @param bool $splitonsubheadings
     * @return array
     */
    private function import(stdClass $book, context_module $context, bool $splitonsubheadings): array {
        global $DB;
        // The core HTML importer reports each chapter as it goes.
        ob_start();
        booktool_wordimport_import($this->create_docx(), $book, $context, $splitonsubheadings);
        ob_end_clean();
        return array_values($DB->get_records('book_chapters', ['bookid' => $book->id], 'pagenum'));
    }

    /**
     * Each Heading 1 becomes a chapter, and an embedded image is stored with its chapter.
     */
    public function test_import(): void {
        [$book, $context] = $this->create_book();
        $chapters = $this->import($book, $context, false);

        $this->assertSame(['The Danube', 'The Rhine'], array_column($chapters, 'title'));
        $this->assertStringContainsString('It passes four capitals.', $chapters[0]->content);
        $this->assertStringContainsString('The Sava is one.', $chapters[0]->content);
        $this->assertStringContainsString('@@PLUGINFILE@@', $chapters[0]->content);
        $this->assertStringContainsString('It ends in the North Sea.', $chapters[1]->content);

        $files = get_file_storage()->get_area_files($context->id, 'mod_book', 'chapter', $chapters[0]->id, 'id', false);
        $this->assertCount(1, $files);
        $this->assertSame(base64_decode(self::PNG), reset($files)->get_content());
    }

    /**
     * Each Heading 2 becomes a subchapter when asked for.
     */
    public function test_import_subchapters(): void {
        [$book, $context] = $this->create_book();
        $chapters = $this->import($book, $context, true);

        $this->assertSame(['The Danube', 'Tributaries', 'The Rhine'], array_column($chapters, 'title'));
        $this->assertEquals([0, 1, 0], array_column($chapters, 'subchapter'));
    }

    /**
     * The whole book and a single chapter can both be exported, images included.
     */
    public function test_export(): void {
        [$book, $context] = $this->create_book();
        $chapters = $this->import($book, $context, false);

        $word = booktool_wordimport_export($book, $context);
        $this->assertStringContainsString('The Danube', $word);
        $this->assertStringContainsString('It ends in the North Sea.', $word);
        $this->assertStringContainsString(self::PNG, preg_replace('/\s+/', '', $word));

        $word = booktool_wordimport_export($book, $context, $chapters[1]->id);
        $this->assertStringContainsString('It ends in the North Sea.', $word);
        $this->assertStringNotContainsString('It passes four capitals.', $word);
    }
}
