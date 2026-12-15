<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

#[\PHPUnit\Framework\Attributes\CoversClass(feed_forms::class)]
final class feed_forms_test extends \advanced_testcase {
    public function test_private_assignment_and_completion(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->setAdminUser();
        $id = feed_forms::write(0, 0, 'save', ['title'=>'План', 'questions'=>[
            ['type'=>'many', 'label'=>'Дни', 'required'=>1, 'options'=>"Пн\nВт"],
            ['type'=>'number', 'label'=>'Часы', 'required'=>1],
        ]]);
        feed_forms::write($id, 1, 'publish', ['people'=>[$user->id, $user->id]]);
        $this->assertEquals(1, $DB->count_records('local_ustar_form_users', ['formid'=>$id]));
        $this->setUser($other);
        $this->assertEmpty(feed_forms::pending($other->id));
        $this->setUser($user);
        $this->assertArrayHasKey($id, feed_forms::pending($user->id));
        feed_forms::write($id, 2, 'answer', ['answers'=>[['0','1'],'0']]);
        $this->assertEmpty(feed_forms::pending($user->id));
        $this->assertSame(["Пн\nВт",'0'], json_decode($DB->get_field('local_ustar_form_users',
            'answers', ['formid'=>$id]), true));
        $this->setAdminUser();
        feed_forms::write($id, 2, 'close', []);
        $this->assertSame('closed', $DB->get_field('local_ustar_forms','status',['id'=>$id]));
    }

    public function test_recipient_cannot_publish(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\invalid_parameter_exception::class);
        feed_forms::write(0, 0, 'save', []);
    }

    public function test_unknown_option_rejected(): void {
        $this->expectException(\invalid_parameter_exception::class);
        feed_forms::validate(feed_forms::questions([['type'=>'choice','label'=>'Ответ','options'=>"Да\nНет"]]), ['2']);
    }
}
