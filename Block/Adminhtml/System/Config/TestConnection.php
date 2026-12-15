<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Renders the Test connection button in place of a configuration field.
 */
class TestConnection extends Field
{
    /** @var string */
    protected $_template = 'MagoAssistant_Creditsafe::system/config/test-connection.phtml';

    public function render(AbstractElement $element): string
    {
        // A button has no value, so no scope label or "Use default" checkbox either
        $element->unsetData(['scope', 'can_use_website_value', 'can_use_default_value']);

        return parent::render($element);
    }

    public function getTestUrl(): string
    {
        return $this->getUrl('mago_creditsafe/connection/test');
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        return $this->toHtml();
    }
}
