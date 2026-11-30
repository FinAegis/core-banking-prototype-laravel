import re

from setuptools import setup, find_packages

with open("README.md", "r", encoding="utf-8") as fh:
    long_description = fh.read()

# The version lives in finaegis/__init__.py, which also puts it in the User-Agent.
with open("finaegis/__init__.py", "r", encoding="utf-8") as fh:
    version = re.search(r'^__version__ = "([^"]+)"', fh.read(), re.M).group(1)

setup(
    name="finaegis",
    version=version,
    author="FinAegis",
    author_email="sdk@finaegis.org",
    description="Official Python SDK for the FinAegis API",
    long_description=long_description,
    long_description_content_type="text/markdown",
    url="https://finaegis.org/developers",
    license="Apache-2.0",
    packages=find_packages(exclude=["tests", "tests.*"]),
    classifiers=[
        "Development Status :: 4 - Beta",
        "Intended Audience :: Developers",
        "Topic :: Software Development :: Libraries :: Python Modules",
        "License :: OSI Approved :: Apache Software License",
        "Programming Language :: Python :: 3",
        "Programming Language :: Python :: 3.8",
        "Programming Language :: Python :: 3.9",
        "Programming Language :: Python :: 3.10",
        "Programming Language :: Python :: 3.11",
        "Programming Language :: Python :: 3.12",
        "Programming Language :: Python :: 3.13",
    ],
    python_requires=">=3.8",
    install_requires=[
        "requests>=2.28.0",
        "urllib3>=1.26.0",
        "python-dateutil>=2.8.0",
    ],
    extras_require={
        "dev": [
            "pytest>=7.0",
            "pytest-cov>=4.0",
            "black>=22.0",
            "flake8>=5.0",
            "mypy>=0.990",
            "requests-mock>=1.9.0",
        ],
    },
    project_urls={
        "Homepage": "https://finaegis.org",
        "Documentation": "https://finaegis.org/developers",
        "Source": "https://github.com/FinAegis/core-banking-prototype-laravel/tree/main/sdks/python",
        "Bug Reports": "https://github.com/FinAegis/core-banking-prototype-laravel/issues",
    },
)