<?php
class DnapaymentsReturnModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        parent::initContent();

        // Only a numeric cart id and a known status go into the page script.
        $this->context->smarty->assign(array(
            'check_url' => $this->context->link->getModuleLink($this->module->name, 'check', array(
                'id_cart' => (int) Tools::getValue('id_cart'),
                'status' => Tools::getValue('status') === 'success' ? 'success' : 'failed',
            ), true)
        ));

        $this->setTemplate('module:dnapayments/views/templates/front/temp_return_page.tpl');
    }
}
