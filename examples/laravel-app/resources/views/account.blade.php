<!doctype html><html lang="en"><meta charset="utf-8"><title>Your account</title><h1>{{ auth('web')->user()->name }}</h1><p>{{ auth('web')->user()->email }}</p>@include('cognito::logout-form')</html>
