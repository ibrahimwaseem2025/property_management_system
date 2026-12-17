<?php

arch('debugging statements are not committed')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();

arch('admin controllers extend the base controller')
    ->expect('App\Http\Controllers\Admin')
    ->toExtend('App\Http\Controllers\Controller');

arch('admin form requests extend FormRequest')
    ->expect('App\Http\Requests\Admin')
    ->toExtend('Illuminate\Foundation\Http\FormRequest');

arch('models live under App\Models')
    ->expect('App\Models')
    ->toExtend('Illuminate\Database\Eloquent\Model')
    ->ignoring('App\Domains\Users\Models\User')
    ->ignoring('App\Models\Concerns');

arch('jobs implement ShouldQueue')
    ->expect('App\Jobs')
    ->toImplement('Illuminate\Contracts\Queue\ShouldQueue');

arch('events live in App\Events namespace')
    ->expect('App\Events')
    ->toBeClasses();

arch('mail classes extend Mailable')
    ->expect('App\Mail')
    ->toExtend('Illuminate\Mail\Mailable');

arch('the payment ledger is append-only — Payment is written only inside the Finance domain (NFR-D01)')
    ->expect('App\Domains\Finance\Models\Payment')
    ->toOnlyBeUsedIn(['App\Domains\Finance', 'Database\Factories', 'App\Domains\Leases\Models', 'App\Providers']);

arch('the payout calculator owns payout writes — OwnerPayout is written only inside the Finance domain')
    ->expect('App\Domains\Finance\Models\OwnerPayout')
    ->toOnlyBeUsedIn(['App\Domains\Finance', 'Database\Factories', 'App\Domains\Leases\Models', 'App\Providers']);
