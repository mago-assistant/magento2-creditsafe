<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MagoAssistant\Creditsafe\Model\Config;

class Environment implements OptionSourceInterface
{
    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::ENVIRONMENT_SANDBOX, 'label' => __('Sandbox')],
            ['value' => Config::ENVIRONMENT_LIVE, 'label' => __('Live')],
        ];
    }
}
