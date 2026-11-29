<?php
declare(strict_types=1);

namespace App\Test\TestCase\View\Helper;

use App\View\AppView;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class CapsFormHelperTest extends TestCase
{
    public static function buttonClasses(): array
    {
        return [
            'default button' => [[], 'btn btn-primary'],
            'custom button' => [['class' => 'btn btn-sm btn-success mr-2'], 'btn btn-sm btn-success mr-2'],
        ];
    }

    #[DataProvider('buttonClasses')]
    public function testButtonClassesAreRenderedOnce(array $options, string $classes): void
    {
        $view = new AppView();
        $html = $view->Form->button('Submit', $options);
        $dom = new \DOMDocument();
        $dom->loadHTML($html);
        $buttons = $dom->getElementsByTagName('button');

        $this->assertCount(1, $buttons);
        $this->assertSame($classes, $buttons->item(0)->getAttribute('class'));
        // Browsers use the first class attribute when a template accidentally emits two.
        $this->assertSame(1, preg_match_all('/\\bclass=/', $html));
    }
}
