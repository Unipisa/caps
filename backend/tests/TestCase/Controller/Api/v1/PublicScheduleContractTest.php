<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\EndpointTestCase;
use Cake\Core\Configure;
use Cake\I18n\DateTime;

class PublicScheduleContractTest extends EndpointTestCase
{
    public function testPublicScheduleHasExactPrivacyOrderingAndTimezoneBehavior(): void
    {
        $timezone = Configure::read('Caps.timezone');
        // Fixed offset tests the day boundary without depending on future DST legislation.
        Configure::write('Caps.timezone', '+02:00');
        try {
            $this->getTableLocator()->get('DegreeSessions')->updateAll(['start_date' => '2100-06-15'], ['id' => 1]);
            $defenses = $this->getTableLocator()->get('ThesisDefenses');
            $defenses->updateAll(['state' => 'approved', 'scheduled_at' => '2100-06-14 23:30:00', 'venue' => 'Room 1', 'public' => false], ['id' => 1]);
            $defenses->updateAll(['state' => 'approved', 'scheduled_at' => '2100-06-15 00:30:00', 'venue' => 'Room 1', 'public' => true], ['id' => 2]);
            foreach ([
                3 => ['approved', '2100-06-15 02:00:00', 'Room 1'],
                4 => ['submitted', '2100-06-15 03:00:00', 'Room 1'],
                5 => ['approved', '2100-06-16 03:00:00', 'Room 1'],
                6 => ['approved', '2100-06-15 03:00:00', '  '],
            ] as $id => [$state, $time, $room]) {
                $this->copyRecord('ThesisDefenses', 1, ['id' => $id, 'state' => $state,
                    'scheduled_at' => new DateTime($time, 'UTC'), 'venue' => $room]);
            }
            $this->api('get', 'degree_sessions/schedule/2100-06-15');
            $data = $this->apiResponse()['data'];
            $this->assertSame([['room' => 'Room 1', 'events' => [
                ['time' => '1:30', 'name' => '123456', 'type' => 'LT'],
                ['time' => '2:30', 'name' => 'GIOVANNI BLU', 'type' => 'LT'],
                ['html' => '&dash;'],
                ['time' => '4:00', 'name' => '123456', 'type' => 'LT'],
            ]]], $data);
            $this->assertResponseNotContains('mario.rossi@rossi.com');
            $this->assertResponseNotContains('Mario Rossi');
            $this->assertResponseNotContains('Thesis 1');
        } finally {
            Configure::write('Caps.timezone', $timezone);
        }
    }
}
