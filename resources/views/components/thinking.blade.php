{{--
    "Brain at work": a brain in the Vault colours whose folds light up in brass while AI reads.
    busy: animate (public/css/app.css, .thinking.is-busy); none when the device asks for reduced motion.
    Decorative: the words next to it say what is happening.
--}}
@props(['busy' => false])
<svg {{ $attributes->class(['thinking', 'is-busy' => $busy]) }} viewBox="0 0 48 48" aria-hidden="true" focusable="false">
    <circle class="thinking-halo" cx="24" cy="24" r="22"/>
    <g class="thinking-brain">
        <path class="thinking-lobe" d="M24 11.5a5.5 5.5 0 0 0-10.2 1.6 5.6 5.6 0 0 0-4.6 8.6 5.8 5.8 0 0 0 1.4 8.9 6 6 0 0 0 6.2 6.4 5.2 5.2 0 0 0 7.2 1.4z"/>
        <path class="thinking-lobe" d="M24 11.5a5.5 5.5 0 0 1 10.2 1.6 5.6 5.6 0 0 1 4.6 8.6 5.8 5.8 0 0 1-1.4 8.9 6 6 0 0 1-6.2 6.4 5.2 5.2 0 0 1-7.2 1.4z"/>
        <path class="thinking-fold thinking-fold-1" d="M17 18.5c2.4-.2 4.4 1.2 5 3.4"/>
        <path class="thinking-fold thinking-fold-2" d="M31 18.5c-2.4-.2-4.4 1.2-5 3.4"/>
        <path class="thinking-fold thinking-fold-3" d="M15.5 28c2.6-.6 5 .6 6.2 2.8"/>
        <path class="thinking-fold thinking-fold-4" d="M32.5 28c-2.6-.6-5 .6-6.2 2.8"/>
        <circle class="thinking-spark thinking-spark-1" cx="17" cy="18.5" r="1.6"/>
        <circle class="thinking-spark thinking-spark-2" cx="31" cy="18.5" r="1.6"/>
        <circle class="thinking-spark thinking-spark-3" cx="15.5" cy="28" r="1.6"/>
        <circle class="thinking-spark thinking-spark-4" cx="32.5" cy="28" r="1.6"/>
    </g>
</svg>
