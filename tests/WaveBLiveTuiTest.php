<?php

/**
 * This file is part of Milpa Live TUI — the terminal transport layer (retained-mode runtime, ANSI painting, node rendering) of the Milpa PHP framework live component system.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/live-tui
 */

declare(strict_types=1);

namespace Milpa\Live\Tests;

use Milpa\Live\Components\Dashboard\DataTableComponent;
use Milpa\Live\Components\Form\SelectComponent;
use Milpa\Live\Components\StateMachineComponent;
use Milpa\Live\Contracts\Component\ComponentDefinitionInterface;
use Milpa\Live\Contracts\Tui\TuiNodeRendererInterface;
use Milpa\Live\Rendering\TuiComponentRenderer;
use Milpa\Live\Tui\NodeRenderers\TextRenderer;
use Milpa\Live\Tui\RetainedTuiLoop;
use Milpa\Live\Tui\RetainedTuiRenderer;
use Milpa\Live\Tui\SimpleTuiLayoutEngine;
use Milpa\Live\Tui\TuiFrameFactory;
use Milpa\Live\Tui\TuiNodeRendererRegistry;
use Milpa\Live\ValueObjects\ComponentContext;
use Milpa\Live\ValueObjects\ComponentContract;
use Milpa\Live\ValueObjects\InteractionRequest;
use Milpa\Live\ValueObjects\InteractionResult;
use Milpa\Live\ValueObjects\RenderRequest;
use Milpa\Live\ValueObjects\RenderTarget;
use Milpa\Live\ValueObjects\StateSnapshot;
use Milpa\Live\ValueObjects\Tui\TuiFrame;
use Milpa\Live\ValueObjects\Tui\TuiNode;
use Milpa\Live\ValueObjects\Tui\TuiRenderContext;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Wave B parity & fixes in `milpa/live-tui` (greenhouse decisions/0650):
 * - `TuiComponentRenderer` renders `state-machine` and `content`, honours message catalogues by locale,
 *   and normalizes scalar maps / JSON string options in `select`.
 * - `TuiNodeRendererRegistry::register()` resolves FIFO (first registered wins, matching its docblock).
 * - `RetainedTuiLoop::nextFrameBytes()` builds the root tree once per frame even with ANSI caret tracking.
 */
final class WaveBLiveTuiTest extends TestCase
{
    public function testTuiComponentRendererSupportsStateMachineWithLocaleAndContentAndSelectOptions(): void
    {
        $rendererEs = new TuiComponentRenderer(locale: 'es');

        $sm = $rendererEs->render(new StateMachineComponent(), new RenderRequest(
            context: new ComponentContext('sm-1'),
            props: ['machine' => [
                'initial' => 'draft',
                'transitions' => [
                    'draft' => ['publish' => ['to' => 'live']],
                    'live' => [],
                ],
            ]],
            target: RenderTarget::TUI,
            options: ['width' => 60],
        ));
        self::assertStringContainsString('Estado:', $sm->output);
        self::assertStringContainsString('draft', $sm->output);
        self::assertStringContainsString('publish', $sm->output);

        $contentComponent = new class () implements ComponentDefinitionInterface {
            public static function contract(): ComponentContract
            {
                return new ComponentContract('content', '1');
            }

            public function mount(array $props, ComponentContext $context): StateSnapshot
            {
                return new StateSnapshot(
                    $context->componentId,
                    'content',
                    '1',
                    ['entries' => 1],
                    [
                        'roles' => ['title' => 'headline', 'body' => 'copy', 'lead' => 'summary', 'meta' => ['author']],
                        'heading' => 'Updates',
                    ],
                );
            }

            public function handle(InteractionRequest $request): InteractionResult
            {
                return new InteractionResult($request->state);
            }
        };

        $content = $rendererEs->render($contentComponent, new RenderRequest(
            context: new ComponentContext('cnt-1'),
            props: [
                'rows' => [
                    ['headline' => 'Release', 'summary' => 'Short', 'author' => 'Rod', 'copy' => 'Body text here'],
                ],
            ],
            target: RenderTarget::TUI,
            options: ['width' => 60],
        ));
        self::assertStringContainsString('Updates', $content->output);
        self::assertStringContainsString('Release', $content->output);
        self::assertStringContainsString('Body text here', $content->output);

        $table = $rendererEs->render(new DataTableComponent(), new RenderRequest(
            context: new ComponentContext('tbl-1'),
            props: ['selectable' => true, 'columns' => [['key' => 'name', 'label' => 'Name']], 'rows' => [['id' => '1', 'name' => 'Alpha']]],
            target: RenderTarget::TUI,
            options: ['width' => 60],
        ));
        self::assertStringContainsString('0 seleccionados', $table->output);

        $select = $rendererEs->render(new SelectComponent(), new RenderRequest(
            context: new ComponentContext('sel-1'),
            props: [
                'name' => 'plan',
                'label' => 'Plan',
                'options' => json_encode(['free' => 'Free Tier', 'pro' => 'Pro Tier'], JSON_THROW_ON_ERROR),
            ],
            target: RenderTarget::TUI,
            options: ['width' => 60],
        ));
        self::assertStringContainsString('Free Tier', $select->output);
        self::assertStringContainsString('Pro Tier', $select->output);
    }

    public function testTuiNodeRendererRegistryResolvesFirstRegisteredFirst(): void
    {
        $specific = new class () implements TuiNodeRendererInterface {
            public function supports(TuiNode $node): bool
            {
                return $node->type === 'text';
            }

            public function render(TuiNode $node, TuiRenderContext $context): TuiFrame
            {
                return TuiFrameFactory::fromLines($context->bounds->width, $context->bounds->height, ['specific']);
            }
        };
        $catchAll = new class () implements TuiNodeRendererInterface {
            public function supports(TuiNode $node): bool
            {
                return true;
            }

            public function render(TuiNode $node, TuiRenderContext $context): TuiFrame
            {
                return TuiFrameFactory::fromLines($context->bounds->width, $context->bounds->height, ['catch-all']);
            }
        };

        $registry = new TuiNodeRendererRegistry();
        $registry->register($specific);
        $registry->register($catchAll);

        self::assertSame($specific, $registry->resolve(new TuiNode('n1', 'text')));
        self::assertSame($catchAll, $registry->resolve(new TuiNode('n2', 'other')));
    }

    public function testRetainedTuiLoopBuildsRootOncePerFrameInAnsiMode(): void
    {
        $registry = new TuiNodeRendererRegistry();
        $registry->register(new TextRenderer());

        $builds = 0;
        $loop = new RetainedTuiLoop(
            new RetainedTuiRenderer(new SimpleTuiLayoutEngine(), $registry),
            static function () use (&$builds): TuiNode {
                $builds++;

                return new TuiNode('root', 'box', children: [
                    new TuiNode('a', 'text', props: ['text' => 'hello']),
                ]);
            },
            ['a'],
            'a',
            40,
            6,
            ansi: true,
        );

        $loop->nextFrameBytes();
        self::assertSame(1, $builds);

        $loop->nextFrameBytes();
        self::assertSame(2, $builds);
    }
}
