<?php

declare(strict_types=1);

namespace Elx\Chatbot\Controller\Adminhtml\Index;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action
{
    /**
     * Authorization resource.
     */
    public const ADMIN_RESOURCE = 'Elx_Chatbot::chatbot';

    /**
     * @param Context $context
     * @param PageFactory $resultPageFactory
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $resultPageFactory
    ) {
        parent::__construct($context);
    }

    /**
     * Render the ELX Chatbot admin page.
     *
     * @return Page
     */
    public function execute(): Page
    {
        $resultPage = $this->resultPageFactory->create();
        $resultPage->getConfig()->getTitle()->prepend(__('ELX Chatbot'));
        $resultPage->setActiveMenu('Elx_Chatbot::chatbot');
        return $resultPage;
    }
}
