@extends('layouts.mail.mail')
@section('content')
    <p class="font-weight-bold">{{ trans('mails/welcome_register.title') }}</p>
    <p>
        {{ trans('mails/welcome_register.description1', ['tippspiel-name' => config('app.name')]) }}
        <br /><br />
        {{ trans('oidc::ui.mail.welcome_active') }}
        <br /><br />
        {{ trans('mails/mail.with-kind-regards') }}
        <br />
        {{ trans('mails/mail.signature') }}
    </p>
@endsection
