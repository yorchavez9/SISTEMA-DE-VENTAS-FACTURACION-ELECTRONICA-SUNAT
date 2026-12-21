<?php

// Reglas usadas por el sistema; las que falten caen al idioma de respaldo.
return [
    'boolean' => 'El campo :attribute debe ser verdadero o falso.',
    'date' => 'El campo :attribute no es una fecha válida.',
    'date_format' => 'El campo :attribute no tiene el formato correcto.',
    'decimal' => 'El campo :attribute admite hasta 2 decimales.',
    'digits' => 'El campo :attribute debe tener :digits dígitos.',
    'email' => 'El campo :attribute debe ser un correo válido.',
    'enum' => 'El valor de :attribute no es válido.',
    'exists' => 'El valor de :attribute no es válido.',
    'extensions' => 'El campo :attribute debe tener una de estas extensiones: :values.',
    'file' => 'El campo :attribute debe ser un archivo.',
    'gt' => ['numeric' => 'El campo :attribute debe ser mayor que :value.'],
    'image' => 'El campo :attribute debe ser una imagen.',
    'in' => 'El valor de :attribute no es válido.',
    'integer' => 'El campo :attribute debe ser un número entero.',
    'max' => [
        'array' => 'El campo :attribute admite como máximo :max elementos.',
        'file' => 'El archivo :attribute no debe superar :max KB.',
        'numeric' => 'El campo :attribute no debe ser mayor que :max.',
        'string' => 'El campo :attribute no debe superar :max caracteres.',
    ],
    'mimes' => 'El campo :attribute debe ser un archivo de tipo: :values.',
    'min' => [
        'array' => 'El campo :attribute debe tener al menos :min elementos.',
        'numeric' => 'El campo :attribute debe ser como mínimo :min.',
        'string' => 'El campo :attribute debe tener al menos :min caracteres.',
    ],
    'numeric' => 'El campo :attribute debe ser un número.',
    'password' => [
        'letters' => 'El campo :attribute debe incluir al menos una letra.',
        'numbers' => 'El campo :attribute debe incluir al menos un número.',
    ],
    'present' => 'El campo :attribute debe estar presente.',
    'regex' => 'El formato de :attribute no es válido.',
    'required' => 'El campo :attribute es obligatorio.',
    'required_if' => 'El campo :attribute es obligatorio.',
    'required_with' => 'El campo :attribute es obligatorio.',
    'size' => ['string' => 'El campo :attribute debe tener :size caracteres.'],
    'string' => 'El campo :attribute debe ser texto.',
    'unique' => 'Ese valor de :attribute ya está registrado.',

    'attributes' => [
        'name' => 'nombre', 'email' => 'correo', 'password' => 'contraseña', 'ruc' => 'RUC', 'razon_social' => 'razón social',
        'direccion' => 'dirección', 'telefono' => 'teléfono', 'num_doc' => 'número de documento', 'tipo_doc' => 'tipo de documento',
        'limite_credito' => 'límite de crédito', 'dias_credito' => 'días de crédito', 'plan_id' => 'plan', 'rol_id' => 'rol', 'sucursal_id' => 'sucursal',
        'cod_local' => 'código de establecimiento', 'tipo_comprobante' => 'tipo de comprobante', 'codigo' => 'código',
        'descripcion' => 'descripción', 'contrasena_certificado' => 'contraseña del certificado', 'nrus_categoria' => 'categoría',
    ],
];
