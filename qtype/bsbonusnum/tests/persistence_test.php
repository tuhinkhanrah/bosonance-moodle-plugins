<?php
namespace qtype_bsbonusnum;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

final class persistence_test extends \advanced_testcase {
    public function test_xml_rejects_missing_answer(): void {
        $this->resetAfterTest();
        $this->expectException(\moodle_exception::class);
        (new \qformat_xml())->readquestions(['<quiz><question type="bsbonusnum">'
            . '<name><text>x</text></name><questiontext><text>Question</text></questiontext>'
            . '<defaultgrade>4</defaultgrade></question></quiz>']);
    }

    public function test_xml_roundtrip(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsbonusnum', 'pi', ['category' => $category->id]);
        $this->assertInstanceOf(\qtype_bsbonusnum_question::class, \question_bank::load_question($created->id));
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        \question_bank::get_qtype('bsbonusnum')->get_question_options($data);
        $data->options->units = [(object)['unit' => 'm', 'multiplier' => 1], (object)['unit' => 'cm', 'multiplier' => 100]];
        $data->options->unitgradingtype = 1;
        $data->options->unitpenalty = 0.25;
        $data->options->showunits = 1;
        $data->options->unitsleft = 0;
        $format = new \qformat_xml();
        $xml = $format->writequestion($data);
        $this->assertStringContainsString('type="bsbonusnum"', $xml);
        $imported = $format->readquestions(["<quiz>\n", $xml, "</quiz>\n"]);
        $this->assertCount(1, $imported);
        $this->assertSame('bsbonusnum', $imported[0]->qtype);
        $this->assertEquals(4, $imported[0]->defaultmark);
        $this->assertCount(count($data->options->answers), $imported[0]->answer);
        $this->assertSame(['m', 'cm'], $imported[0]->unit);
        $this->assertEquals([1, 100], $imported[0]->multiplier);
        $this->assertEquals(1, $imported[0]->unitgradingtype);
        $this->assertEquals(0.25, $imported[0]->unitpenalty);
        $this->assertEquals(1, $imported[0]->showunits);
    }
}
