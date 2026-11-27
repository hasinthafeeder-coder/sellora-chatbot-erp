# Project overview

## What Sellora is

Sellora is an AI-powered social-commerce platform. Long-term, it will help businesses manage social-media sales with an AI sales chatbot and an integrated ERP.

## What we are building now

We are **not** building the ERP yet.

The first development phase is **SELLORA AI SALES PROOF**.

The goal of this phase is to prove that an AI chatbot can:

1. Understand customers naturally
2. Answer product questions
3. Understand product variants
4. Handle Sinhala, English, Tamil, and mixed-language conversations
5. Handle basic sales conversations
6. Collect customer/order information
7. Produce a structured order proposal
8. Validate the proposal before creating an order
9. Know when to hand over to a human
10. Avoid inventing product, stock, price, or delivery information

## What is intentionally out of scope

Do not build in this phase:

- full ERP
- suppliers / resellers / call centers / couriers
- finance / commissions / payments
- advanced inventory and reporting
- full user management
- social-media channel integrations
- OpenAI or non-Gemini AI providers

## Strategy

**Chatbot proof comes before full ERP development.**

We establish a modular monolith foundation first, then add a small Gemini-powered chatbot experiment, then expand only what the proof requires.

## Product independence

Sellora is completely independent from Feeder ERP. No Feeder ERP code, database, migrations, models, authentication, business rules, or architecture may be reused or connected.
