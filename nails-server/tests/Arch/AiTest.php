<?php

/*
 * SDK laravel/ai 1.5.0 сховано за контрактами модуля Ai (арх. 8.0 п. 4, задача 1.5.2): інші модулі працюють з
 * AgentGateway, SttGateway і AgentTool, а не з агентами, інструментами й відповідями SDK.
 */

arch('only the Ai module uses the laravel/ai SDK')
    ->expect('Laravel\Ai')
    ->toOnlyBeUsedIn('App\Modules\Ai');
