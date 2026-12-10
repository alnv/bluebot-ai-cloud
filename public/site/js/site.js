/* bluebot AI Cloud – website (copied from the Bluebot landing page). Vanilla JS, no dependencies. */
(function () {
    'use strict';

    var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ------------------------------------------------------------ header: background after scrolling, mobile menu */
    var header = document.querySelector('[data-header]');
    var toggle = document.querySelector('[data-nav-toggle]');

    function onScroll() {
        if (header) {
            header.classList.toggle('is-scrolled', window.scrollY > 8);
        }
    }

    function setMenu(open) {
        if (!header || !toggle) {
            return;
        }
        header.classList.toggle('is-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        var label = toggle.querySelector('[data-nav-toggle-label]');
        if (label) {
            label.textContent = open ? toggle.dataset.labelClose : toggle.dataset.labelOpen;
        }
    }

    onScroll();
    window.addEventListener('scroll', onScroll, {passive: true});

    if (toggle) {
        toggle.addEventListener('click', function () {
            setMenu(toggle.getAttribute('aria-expanded') !== 'true');
        });

        // close after choosing an anchor, with Escape and when switching to the desktop layout
        document.getElementById('site-nav').addEventListener('click', function (event) {
            if (event.target.closest('a')) {
                setMenu(false);
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && header.classList.contains('is-open')) {
                setMenu(false);
                toggle.focus();
            }
        });
        window.matchMedia('(min-width: 1101px)').addEventListener('change', function (query) {
            if (query.matches) {
                setMenu(false);
            }
        });
    }

    /* ------------------------------------------------------------ reveal sections on scroll */
    var revealed = document.querySelectorAll('[data-reveal]');

    if ('IntersectionObserver' in window && !reducedMotion) {
        var revealObserver = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    revealObserver.unobserve(entry.target);
                }
            });
        }, {rootMargin: '0px 0px -8% 0px', threshold: .08});

        revealed.forEach(function (element) {
            revealObserver.observe(element);
        });
    } else {
        revealed.forEach(function (element) {
            element.classList.add('is-visible');
        });
    }

    /* ------------------------------------------------------------ pipeline: steps light up one after another */
    var pipeline = document.querySelector('[data-pipeline]');

    if (pipeline) {
        var steps = pipeline.querySelectorAll('.pipeline__step');
        var timer = null;
        var current = 0;

        var show = function (index) {
            steps.forEach(function (step, i) {
                step.classList.toggle('is-active', i <= index);
            });
            pipeline.style.setProperty('--progress', steps.length > 1 ? String(index / (steps.length - 1)) : '1');
        };

        if (reducedMotion || !('IntersectionObserver' in window)) {
            show(steps.length - 1);
        } else {
            show(0);
            new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting && !timer) {
                        timer = window.setInterval(function () {
                            current = (current + 1) % (steps.length + 2);
                            // hold the full pipeline for two beats, then start again
                            show(Math.min(current, steps.length - 1));
                        }, 900);
                    } else if (!entry.isIntersecting && timer) {
                        window.clearInterval(timer);
                        timer = null;
                    }
                });
            }, {threshold: .3}).observe(pipeline);
        }
    }

    /* ------------------------------------------------------------ hero robot: pupils follow the pointer */
    var robot = document.querySelector('.robot');

    if (robot && !reducedMotion && window.matchMedia('(pointer: fine)').matches) {
        var pupils = robot.querySelectorAll('.robot__pupil');
        var pending = false;
        var pointer = {x: 0, y: 0};

        var look = function () {
            pending = false;
            var box = robot.getBoundingClientRect();
            // eyes sit at roughly 34 % of the robot's height
            var dx = pointer.x - (box.left + box.width / 2);
            var dy = pointer.y - (box.top + box.height * .34);
            var distance = Math.sqrt(dx * dx + dy * dy) || 1;
            var reach = Math.min(1, distance / 300) * 5;
            var x = (dx / distance) * reach;
            var y = (dy / distance) * reach;
            pupils.forEach(function (pupil) {
                pupil.style.transform = 'translate(' + x.toFixed(2) + 'px,' + y.toFixed(2) + 'px)';
            });
        };

        window.addEventListener('pointermove', function (event) {
            pointer.x = event.clientX;
            pointer.y = event.clientY;
            if (!pending) {
                pending = true;
                window.requestAnimationFrame(look);
            }
        }, {passive: true});

        document.documentElement.addEventListener('pointerleave', function () {
            pupils.forEach(function (pupil) {
                pupil.style.transform = '';
            });
        });
    }

    /* ------------------------------------------------------------ hero: slowly moving network of nodes */
    var canvas = document.querySelector('[data-network]');

    if (canvas && canvas.getContext && !reducedMotion) {
        var context = canvas.getContext('2d');
        var nodes = [];
        var width = 0;
        var height = 0;
        var ratio = 1;
        var running = true;
        var frame = null;

        var resize = function () {
            ratio = Math.min(window.devicePixelRatio || 1, 2);
            width = canvas.clientWidth;
            height = canvas.clientHeight;
            canvas.width = width * ratio;
            canvas.height = height * ratio;
            context.setTransform(ratio, 0, 0, ratio, 0, 0);

            var count = Math.round(Math.min(90, (width * height) / 16000));
            nodes = [];
            for (var n = 0; n < count; n++) {
                nodes.push({
                    x: Math.random() * width,
                    y: Math.random() * height,
                    vx: (Math.random() - .5) * .25,
                    vy: (Math.random() - .5) * .25
                });
            }
        };

        var draw = function () {
            context.clearRect(0, 0, width, height);
            var max = 140;

            for (var a = 0; a < nodes.length; a++) {
                var p = nodes[a];
                p.x += p.vx;
                p.y += p.vy;
                if (p.x < 0 || p.x > width) { p.vx *= -1; }
                if (p.y < 0 || p.y > height) { p.vy *= -1; }

                for (var b = a + 1; b < nodes.length; b++) {
                    var q = nodes[b];
                    var dx = p.x - q.x;
                    var dy = p.y - q.y;
                    var distance = Math.sqrt(dx * dx + dy * dy);
                    if (distance < max) {
                        context.strokeStyle = 'rgba(0, 112, 192,' + (1 - distance / max) * .22 + ')';
                        context.lineWidth = 1;
                        context.beginPath();
                        context.moveTo(p.x, p.y);
                        context.lineTo(q.x, q.y);
                        context.stroke();
                    }
                }

                context.fillStyle = 'rgba(0, 112, 192, .55)';
                context.beginPath();
                context.arc(p.x, p.y, 1.6, 0, Math.PI * 2);
                context.fill();
            }

            frame = running ? window.requestAnimationFrame(draw) : null;
        };

        resize();
        draw();

        var resizeTimer = null;
        window.addEventListener('resize', function () {
            window.clearTimeout(resizeTimer);
            resizeTimer = window.setTimeout(resize, 150);
        });

        // pause while the hero is not visible or the tab is hidden
        var setRunning = function (value) {
            running = value;
            if (running && !frame) {
                frame = window.requestAnimationFrame(draw);
            }
        };
        if ('IntersectionObserver' in window) {
            new IntersectionObserver(function (entries) {
                setRunning(entries[0].isIntersecting && !document.hidden);
            }).observe(canvas);
        }
        document.addEventListener('visibilitychange', function () {
            setRunning(!document.hidden);
        });
    }
})();
